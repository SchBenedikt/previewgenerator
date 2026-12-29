<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Service;

use OCA\Files_External\Service\GlobalStoragesService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\StorageInvalidException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Fills the preview_generation queue with every previewable file of one user
 * (or all users) that is not queued yet.
 *
 * This replaces a full `preview:generate-all` traversal when the goal is to
 * pre-warm hundreds of thousands of images: generating previews is then done
 * by the regular, limited, pausable background workers instead of one long
 * foreground run. Queue lookups cover one batch of candidates at a time.
 */
class SeedService {
	private const BATCH_SIZE = 500;

	private ?GlobalStoragesService $globalService = null;
	private ?LoggerInterface $logger = null;

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $userManager,
		private readonly IPreview $previewGenerator,
		private readonly IDBConnection $connection,
		private readonly JobStateService $jobState,
		private readonly ITimeFactory $time,
		ContainerInterface $container,
	) {
		try {
			$this->globalService = $container->get(GlobalStoragesService::class);
		} catch (ContainerExceptionInterface $e) {
			$this->globalService = null;
		}
	}

	public function setLogger(LoggerInterface $logger): void {
		$this->logger = $logger;
	}

	/**
	 * Seed the queue. Returns the number of newly queued files.
	 * If $userId is null every seen user is seeded.
	 */
	public function seed(?string $userId): int {
		$this->jobState->beginSeed($userId ?? 'all');
		$total = 0;
		try {
			if ($userId !== null && $userId !== '') {
				$user = $this->userManager->get($userId);
				if ($user !== null) {
					$total = $this->seedUser($user, $total);
				}
			} else {
				$this->userManager->callForSeenUsers(function (IUser $user) use (&$total): void {
					$total += $this->seedUser($user, $total);
				});
			}
		} finally {
			$this->jobState->finishSeed();
		}
		return $total;
	}

	private function seedUser(IUser $user, int $offset): int {
		if ($this->jobState->isPaused()) {
			return 0;
		}
		\OC_Util::tearDownFS();
		\OC_Util::setupFS($user->getUID());
		try {
			$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		} catch (NotFoundException $e) {
			return 0;
		}
		$pending = [];
		$inserted = 0;
		foreach ($this->walk($userFolder, $this->getNoPreviewMountPaths($user)) as $fileId) {
			$pending[$fileId] = true;
			if (count($pending) === self::BATCH_SIZE) {
				$inserted += $this->queueBatch($user->getUID(), $pending);
				$pending = [];
				$this->jobState->seedProgress($offset + $inserted);
			}
		}
		$inserted += $this->queueBatch($user->getUID(), $pending);
		$this->jobState->seedProgress($offset + $inserted);
		return $inserted;
	}

	/** @param array<int, true> $pending */
	private function queueBatch(string $uid, array $pending): int {
		if ($pending === [] || $this->jobState->isPaused()) {
			return 0;
		}
		$qb = $this->connection->getQueryBuilder();
		$qb->select('file_id')
			->from('preview_generation')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->in(
				'file_id',
				$qb->createNamedParameter(array_keys($pending), IQueryBuilder::PARAM_INT_ARRAY),
			));
		$result = $qb->executeQuery();
		foreach ($result->fetchFirstColumn() as $id) {
			unset($pending[(int)$id]);
		}
		$result->closeCursor();

		$inserted = 0;
		foreach (array_keys($pending) as $fileId) {
			$qb = $this->connection->getQueryBuilder();
			$qb->insert('preview_generation')
				->setValue('uid', $qb->createNamedParameter($uid))
				->setValue('file_id', $qb->createNamedParameter($fileId))
				->setValue('queued_at', $qb->createNamedParameter($this->time->getTime()));
			$inserted += $qb->executeStatement();
		}
		return $inserted;
	}

	/**
	 * @return string[]
	 */
	private function getNoPreviewMountPaths(IUser $user): array {
		if ($this->globalService === null) {
			return [];
		}
		$mountPaths = [];
		$userId = $user->getUID();
		try {
			$mounts = $this->globalService->getStorageForAllUsers();
		} catch (\Throwable $e) {
			return [];
		}
		foreach ($mounts as $mount) {
			$applicable = $mount->getApplicableUsers();
			$options = $mount->getMountOptions();
			if (in_array($userId, $applicable, true) && ($options['previews'] ?? true) === false) {
				$userFolder = $this->rootFolder->getUserFolder($userId)->getPath();
				$mountPaths[] = $userFolder . $mount->getMountPoint();
			}
		}
		return $mountPaths;
	}

	/**
	 * @param string[] $noPreviewMountPaths
	 * @return \Generator<int, int>
	 */
	private function walk(Folder $folder, array $noPreviewMountPaths): \Generator {
		if ($this->jobState->isPaused()) {
			return;
		}
		try {
			if ($folder->nodeExists('.nomedia') || in_array($folder->getPath(), $noPreviewMountPaths, true)) {
				return;
			}
			// Also skip mounts/groups/everyone with previews disabled, resolved
			// from the effective mount (#702 spirit, same as Generate).
			$mount = $folder->getMountPoint();
			if ($mount !== null && !$mount->getOption('previews', true)) {
				return;
			}
			$nodes = $folder->getDirectoryListing();
		} catch (StorageNotAvailableException|StorageInvalidException|NotFoundException $e) {
			$this->logger?->warning('Seed: skipping unavailable folder ' . $folder->getPath() . ': ' . $e->getMessage());
			return;
		}

		foreach ($nodes as $node) {
			if ($this->jobState->isPaused()) {
				return;
			}
			if ($node instanceof Folder) {
				yield from $this->walk($node, $noPreviewMountPaths);
			} elseif ($node instanceof File) {
				$name = $node->getName();
				if (str_starts_with($name, '.') || $name === 'Thumbs.db' || $name === 'desktop.ini') {
					continue;
				}
				$fileId = $node->getId();
				if ($fileId !== null && $this->previewGenerator->isMimeSupported($node->getMimeType())) {
					yield $fileId;
				}
			}
		}
	}
}
