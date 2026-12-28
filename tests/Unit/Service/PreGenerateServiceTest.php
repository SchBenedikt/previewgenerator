<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Tests\Unit\Service;

use OC\DB\Exceptions\DbalException;
use OCA\PreviewGenerator\Service\ConfigService;
use OCA\PreviewGenerator\Service\EncryptionService;
use OCA\PreviewGenerator\Service\JobStateService;
use OCA\PreviewGenerator\Service\NoMediaService;
use OCA\PreviewGenerator\Service\PreGenerateService;
use OCA\PreviewGenerator\SizeHelper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class PreGenerateServiceTest extends TestCase {
	public function testRequeueContinuesAfterDuplicateConflict(): void {
		$duplicate = new class extends DbalException {
			public function __construct() {
			}

			public function getReason(): ?int {
				return Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		};
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$queryBuilder->method('insert')->willReturnSelf();
		$queryBuilder->method('setValue')->willReturnSelf();
		$queryBuilder->method('createNamedParameter')->willReturnArgument(0);
		$attempts = 0;
		$queryBuilder->expects($this->exactly(2))
			->method('executeStatement')
			->willReturnCallback(function () use (&$attempts, $duplicate): int {
				if ($attempts++ === 0) {
					throw $duplicate;
				}
				return 1;
			});
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturn($queryBuilder);
		$service = new PreGenerateService(
			$this->createMock(IRootFolder::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IPreview::class),
			$this->createMock(IConfig::class),
			$connection,
			$this->createMock(EncryptionService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(SizeHelper::class),
			$this->createMock(NoMediaService::class),
			$this->createMock(ConfigService::class),
			$this->createMock(JobStateService::class),
		);

		$requeue = new \ReflectionMethod(PreGenerateService::class, 'requeue');
		$requeue->invoke($service, [
			['uid' => 'alice', 'file_id' => 1, 'queued_at' => 100],
			['uid' => 'alice', 'file_id' => 2, 'queued_at' => 101],
		]);
	}
}
