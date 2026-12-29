<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Tests\Unit\Service;

use OCA\PreviewGenerator\Service\JobStateService;
use OCA\PreviewGenerator\Service\SeedService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class SeedServiceTest extends TestCase {
	public function testOnlyMissingIdsAreInserted(): void {
		$connection = $this->createMock(IDBConnection::class);
		$state = $this->createMock(JobStateService::class);
		$service = new SeedService(
			$this->createMock(IRootFolder::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IPreview::class),
			$connection,
			$state,
			$this->createMock(ITimeFactory::class),
			$this->createMock(ContainerInterface::class),
		);
		$select = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'andWhere'] as $method) {
			$select->method($method)->willReturnSelf();
		}
		$select->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$select->expects($this->exactly(2))->method('createNamedParameter')
			->withConsecutive(['alice'], [[7, 8], IQueryBuilder::PARAM_INT_ARRAY])
			->willReturn(':uid', ':files');
		$result = $this->createMock(IResult::class);
		$result->method('fetchFirstColumn')->willReturn(['7']);
		$result->expects($this->once())->method('closeCursor');
		$select->method('executeQuery')->willReturn($result);

		$insert = $this->createMock(IQueryBuilder::class);
		$insert->expects($this->once())->method('insert')->with('preview_generation')->willReturnSelf();
		$insert->method('setValue')->willReturnSelf();
		$insert->expects($this->exactly(3))->method('createNamedParameter')
			->withConsecutive(['alice'], [8], [0])->willReturn(':uid', ':file', ':time');
		$insert->expects($this->once())->method('executeStatement')->willReturn(1);
		$connection->expects($this->exactly(2))->method('getQueryBuilder')->willReturn($select, $insert);

		$batch = new \ReflectionMethod(SeedService::class, 'queueBatch');
		self::assertSame(0, $batch->invoke($service, 'alice', []));
		self::assertSame(1, $batch->invoke($service, 'alice', [7 => true, 8 => true]));
	}
}
