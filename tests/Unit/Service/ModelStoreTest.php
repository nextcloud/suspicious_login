<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SuspiciousLogin\Tests\Unit\Service;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\SuspiciousLogin\Db\Model;
use OCA\SuspiciousLogin\Db\ModelMapper;
use OCA\SuspiciousLogin\Service\Ipv4Strategy;
use OCA\SuspiciousLogin\Service\IpV6Strategy;
use OCA\SuspiciousLogin\Service\ModelStore;
use OCP\App\IAppManager;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;

class ModelStoreTest extends TestCase {

	private ModelMapper&MockObject $modelMapper;
	private IAppData&MockObject $appData;
	private ICacheFactory&Stub $cacheFactory;
	/** @var string[] */
	private array $loggedErrors = [];
	private ModelStore $modelStore;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->modelMapper = $this->createMock(ModelMapper::class);
		$this->appData = $this->createMock(IAppData::class);
		$this->cacheFactory = $this->createStub(ICacheFactory::class);
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('error')
			->willReturnCallback(function (string $message): void {
				$this->loggedErrors[] = $message;
			});

		$this->modelStore = new ModelStore(
			$this->modelMapper,
			$this->appData,
			$this->createStub(IAppManager::class),
			$this->createStub(ITempManager::class),
			$this->cacheFactory,
			$logger,
		);
	}

	private function createModelWithId(int $id): Model {
		$model = new Model();
		$model->setId($id);
		return $model;
	}

	private function expectFindOldReturns(array $ipv4Models, array $ipv6Models): void {
		$this->modelMapper->expects(self::exactly(2))
			->method('findOld')
			->willReturnMap([
				[ModelStore::MODELS_TO_KEEP, Ipv4Strategy::getTypeName(), $ipv4Models],
				[ModelStore::MODELS_TO_KEEP, IpV6Strategy::getTypeName(), $ipv6Models],
			]);
	}

	private static function expectedCacheKey(int $id): string {
		return "suspicious_login_model_$id";
	}

	public function testCleanupDoesNothingWhenNoOldModels(): void {
		$this->expectFindOldReturns([], []);

		$this->appData->expects(self::never())
			->method('getFolder');
		$this->modelMapper->expects(self::never())
			->method('delete');

		$this->modelStore->cleanup();
	}

	public function testCleanupRemovesOldModelsFromBothStrategies(): void {
		$model1 = $this->createModelWithId(1);
		$model2 = $this->createModelWithId(2);

		$this->expectFindOldReturns([$model1], [$model2]);

		$file1 = $this->createMock(ISimpleFile::class);
		$file1->expects(self::once())->method('delete');
		$file2 = $this->createMock(ISimpleFile::class);
		$file2->expects(self::once())->method('delete');

		$modelsFolder = $this->createMock(ISimpleFolder::class);
		$modelsFolder->expects(self::exactly(2))
			->method('getFile')
			->willReturnMap([
				['1', $file1],
				['2', $file2],
			]);

		$this->appData->expects(self::exactly(2))
			->method('getFolder')
			->with(ModelStore::APPDATA_MODELS_FOLDER)
			->willReturn($modelsFolder);

		$this->cacheFactory->method('isLocalCacheAvailable')->willReturn(false);

		$deletedModels = [];
		$this->modelMapper->expects(self::exactly(2))
			->method('delete')
			->willReturnCallback(function (Model $model) use (&$deletedModels) {
				$deletedModels[] = $model;
				return $model;
			});

		$this->modelStore->cleanup();

		self::assertSame([$model1, $model2], $deletedModels);
	}

	public function testCleanupDeletesDbRecordWhenModelFileNotFound(): void {
		$model = $this->createModelWithId(42);

		$this->expectFindOldReturns([$model], []);

		$modelsFolder = $this->createMock(ISimpleFolder::class);
		$modelsFolder->expects(self::once())
			->method('getFile')
			->with('42')
			->willThrowException(new NotFoundException());

		$this->appData->expects(self::once())
			->method('getFolder')
			->with(ModelStore::APPDATA_MODELS_FOLDER)
			->willReturn($modelsFolder);

		$this->cacheFactory->method('isLocalCacheAvailable')->willReturn(false);

		$this->modelMapper->expects(self::once())
			->method('delete')
			->with($model);

		$this->modelStore->cleanup();
	}

	public function testCleanupDeletesDbRecordWhenModelsFolderNotFound(): void {
		$model = $this->createModelWithId(10);

		$this->expectFindOldReturns([$model], []);

		$this->appData->expects(self::once())
			->method('getFolder')
			->with(ModelStore::APPDATA_MODELS_FOLDER)
			->willThrowException(new NotFoundException());

		$this->cacheFactory->method('isLocalCacheAvailable')->willReturn(false);

		$this->modelMapper->expects(self::once())
			->method('delete')
			->with($model);

		$this->modelStore->cleanup();
	}

	public function testCleanupRemovesOnlyIpv6Models(): void {
		$model = $this->createModelWithId(5);

		$this->expectFindOldReturns([], [$model]);

		$file = $this->createMock(ISimpleFile::class);
		$file->expects(self::once())->method('delete');

		$modelsFolder = $this->createMock(ISimpleFolder::class);
		$modelsFolder->expects(self::once())
			->method('getFile')
			->with('5')
			->willReturn($file);

		$this->appData->expects(self::once())
			->method('getFolder')
			->with(ModelStore::APPDATA_MODELS_FOLDER)
			->willReturn($modelsFolder);

		$this->cacheFactory->method('isLocalCacheAvailable')->willReturn(false);

		$this->modelMapper->expects(self::once())
			->method('delete')
			->with($model);

		$this->modelStore->cleanup();
	}

	public function testCleanupKeepsDbRecordAndContinuesWhenFileDeletionFails(): void {
		$model1 = $this->createModelWithId(1);
		$model2 = $this->createModelWithId(2);

		$this->expectFindOldReturns([$model1, $model2], []);

		$file1 = $this->createMock(ISimpleFile::class);
		$file1->expects(self::once())
			->method('delete')
			->willThrowException(new NotPermittedException('Read-only storage'));
		$file2 = $this->createMock(ISimpleFile::class);
		$file2->expects(self::once())->method('delete');

		$modelsFolder = $this->createMock(ISimpleFolder::class);
		$modelsFolder->expects(self::exactly(2))
			->method('getFile')
			->willReturnMap([
				['1', $file1],
				['2', $file2],
			]);

		$this->appData->expects(self::exactly(2))
			->method('getFolder')
			->with(ModelStore::APPDATA_MODELS_FOLDER)
			->willReturn($modelsFolder);

		$this->cacheFactory->method('isLocalCacheAvailable')->willReturn(false);

		$this->modelMapper->expects(self::once())
			->method('delete')
			->with($model2);

		$this->modelStore->cleanup();

		self::assertSame(['Could not clean up old model 1'], $this->loggedErrors);
	}

	public function testCleanupContinuesWhenDbDeletionFails(): void {
		$model1 = $this->createModelWithId(1);
		$model2 = $this->createModelWithId(2);

		$this->expectFindOldReturns([$model1, $model2], []);

		$this->appData->expects(self::exactly(2))
			->method('getFolder')
			->with(ModelStore::APPDATA_MODELS_FOLDER)
			->willThrowException(new NotFoundException());

		$this->cacheFactory->method('isLocalCacheAvailable')->willReturn(false);

		$this->modelMapper->expects(self::exactly(2))
			->method('delete')
			->willReturnCallback(static fn (Model $model): Model => $model === $model1
				? throw new \Exception('DB error')
				: $model);

		$this->modelStore->cleanup();

		self::assertSame(['Could not clean up old model 1'], $this->loggedErrors);
	}

	public static function cacheAvailabilityDataProvider(): array {
		return [
			'cache available' => [true],
			'cache unavailable' => [false],
		];
	}

	#[DataProvider('cacheAvailabilityDataProvider')]
	public function testCleanupHandlesCacheEviction(bool $cacheAvailable): void {
		$model = $this->createModelWithId(7);

		$this->expectFindOldReturns([$model], []);

		$modelsFolder = $this->createMock(ISimpleFolder::class);
		$file = $this->createMock(ISimpleFile::class);
		$file->expects(self::once())->method('delete');
		$modelsFolder->method('getFile')->with('7')->willReturn($file);

		$this->appData->method('getFolder')
			->with(ModelStore::APPDATA_MODELS_FOLDER)
			->willReturn($modelsFolder);

		$cache = $this->createMock(ICache::class);
		$cache->expects($cacheAvailable ? self::once() : self::never())
			->method('remove')
			->with(self::expectedCacheKey(7));
		$this->cacheFactory->method('isLocalCacheAvailable')->willReturn($cacheAvailable);
		$this->cacheFactory->method('createLocal')->willReturn($cache);

		$this->modelMapper->expects(self::once())
			->method('delete')
			->with($model);

		$this->modelStore->cleanup();
	}
}
