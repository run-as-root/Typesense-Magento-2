<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer;

use Magento\Framework\App\Area;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\App\Emulation;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\AliasManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionSettingsProviderInterface;
use RunAsRoot\TypeSense\Api\EntityIndexerInterface;
use RunAsRoot\TypeSense\Api\SelfMaintainedEntityInterface;
use RunAsRoot\TypeSense\Model\Collection\ApplierFailedException;
use RunAsRoot\TypeSense\Model\Collection\CollectionNameResolver;
use RunAsRoot\TypeSense\Model\Collection\ZeroDowntimeService;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\BatchImportService;
use RunAsRoot\TypeSense\Model\Indexer\DocumentDeleter;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use RunAsRoot\TypeSense\Model\Indexer\IndexerOrchestrator;
use RunAsRoot\TypeSense\Model\Indexer\PendingUpdates;
use RunAsRoot\TypeSense\Model\Indexer\SchemaChangeHandler;

final class IndexerOrchestratorTest extends TestCase
{
    private EntityIndexerInterface&Stub $indexer;
    private ZeroDowntimeService&Stub $zeroDowntimeService;
    private BatchImportService&Stub $batchImportService;
    private CollectionNameResolver&Stub $nameResolver;
    private TypeSenseConfigInterface&Stub $config;
    private StoreRepositoryInterface&Stub $storeRepository;
    private AliasManagerInterface&Stub $aliasManager;
    private CollectionManagerInterface&Stub $collectionManager;
    private DocumentDeleter&Stub $documentDeleter;
    private LoggerInterface&Stub $logger;
    private Emulation&Stub $emulation;
    private SchemaChangeHandler&Stub $schemaChangeHandler;
    private LockManagerInterface&Stub $lockManager;
    private PendingUpdates&Stub $pendingUpdates;

    protected function setUp(): void
    {
        $this->indexer = $this->createStub(EntityIndexerInterface::class);
        $this->configureIndexer($this->indexer);

        $this->zeroDowntimeService = $this->createStub(ZeroDowntimeService::class);
        $this->batchImportService = $this->createStub(BatchImportService::class);
        $this->nameResolver = $this->createStub(CollectionNameResolver::class);
        $this->nameResolver->method('resolve')->willReturn('rar_product_de');

        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isEntityIndexingEnabled')->willReturn(true);

        $store = $this->createStore(3, 'de', true);
        $this->storeRepository = $this->createStub(StoreRepositoryInterface::class);
        $this->storeRepository->method('getList')->willReturn([$store]);

        $this->aliasManager = $this->createStub(AliasManagerInterface::class);
        $this->collectionManager = $this->createStub(CollectionManagerInterface::class);
        $this->documentDeleter = $this->createStub(DocumentDeleter::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->emulation = $this->createStub(Emulation::class);
        $this->schemaChangeHandler = $this->createStub(SchemaChangeHandler::class);
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->pendingUpdates = $this->createStub(PendingUpdates::class);
    }

    private function configureIndexer(EntityIndexerInterface&Stub $indexer): void
    {
        $indexer->method('getSchemaFields')->willReturn([['name' => 'title', 'type' => 'string']]);
        $indexer->method('buildDocuments')->willReturn([['id' => '5']]);
        $indexer->method('getDocumentId')->willReturnCallback(static fn (int $id): string => (string) $id);
    }

    public function test_partial_reindex_imports_into_alias_without_swapping(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->aliasManager = $this->createMock(AliasManagerInterface::class);
        $this->aliasManager->method('aliasExists')->with('rar_product_de')->willReturn(true);

        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::never())->method('startReindex');
        $this->zeroDowntimeService->expects(self::never())->method('finishReindex');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::once())
            ->method('import')
            ->with('rar_product_de', self::anything(), 3)
            ->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product', [5]);
    }

    public function test_partial_reindex_skips_store_when_alias_missing(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->aliasManager->method('aliasExists')->willReturn(false);
        $this->collectionManager->method('collectionExists')->willReturn(false);

        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::never())->method('startReindex');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');
        $messages = [];
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->logger->method('info')->willReturnCallback(
            static function (string $message) use (&$messages): void {
                $messages[] = $message;
            },
        );

        $this->buildSut()->reindex('product', [5]);

        $skipMessages = array_filter(
            $messages,
            static fn (string $message): bool => str_contains($message, 'full reindex required'),
        );
        self::assertNotEmpty($skipMessages);
    }

    public function test_partial_reindex_deletes_ids_not_yielded_by_indexer(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->aliasManager = $this->createMock(AliasManagerInterface::class);
        $this->aliasManager->method('aliasExists')->with('rar_product_de')->willReturn(true);
        $this->batchImportService->method('import')->willReturnCallback(
            static function (string $name, iterable $documents): array {
                foreach ($documents as $document) {
                    unset($document);
                }
                return ['success' => 1, 'failed' => 0, 'total' => 1];
            },
        );

        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->expects(self::once())
            ->method('deleteByIds')
            ->with('rar_product_de', ['6', '7'], 3);

        $this->buildSut()->reindex('product', [5, 6, 7]);
    }

    public function test_partial_reindex_does_not_delete_when_all_ids_yielded(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturnCallback(
            static function (string $name, iterable $documents): array {
                foreach ($documents as $document) {
                    unset($document);
                }
                return ['success' => 1, 'failed' => 0, 'total' => 1];
            },
        );

        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->expects(self::never())->method('deleteByIds');

        $this->buildSut()->reindex('product', [5]);
    }

    public function test_partial_reindex_maps_entity_ids_to_document_ids_before_diffing(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->indexer = $this->createStub(EntityIndexerInterface::class);
        $this->indexer->method('getDocumentId')
            ->willReturnCallback(static fn (int $id): string => 'customer_' . $id);
        $this->indexer->method('buildDocuments')->willReturn([['id' => 'customer_5']]);
        $this->batchImportService->method('import')->willReturnCallback(
            static function (string $name, iterable $documents): array {
                foreach ($documents as $document) {
                    unset($document);
                }
                return ['success' => 1, 'failed' => 0, 'total' => 1];
            },
        );

        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->expects(self::once())
            ->method('deleteByIds')
            ->with('rar_product_de', ['customer_6'], 3);

        $this->buildSut()->reindex('product', [5, 6]);
    }

    public function test_full_reindex_never_deletes_documents(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);
        $this->collectionManager->method('collectionExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->expects(self::never())->method('deleteByIds');

        $this->buildSut()->reindex('product');
    }

    public function test_full_reindex_uses_versioned_collection_and_swaps(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);

        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::once())
            ->method('startReindex')
            ->willReturn('rar_product_de_v2');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::once())
            ->method('import')
            ->with('rar_product_de_v2', self::anything(), 3)
            ->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->expects(self::once())
            ->method('finishReindex')
            ->with('product', 'de', 'rar_product_de_v2', 3);

        $this->buildSut()->reindex('product');
    }

    public function test_failed_zero_downtime_build_deletes_new_collection_and_rethrows(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willThrowException(new \RuntimeException('import failed'));

        $this->collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->collectionManager->expects(self::once())->method('deleteCollection')->with('rar_product_de_v2');
        $this->zeroDowntimeService->expects(self::never())->method('finishReindex');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('import failed');

        $this->buildSut()->reindex('product');
    }

    public function test_failed_appliers_delete_the_new_collection_and_rethrow(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->method('finishReindex')
            ->willThrowException(new ApplierFailedException('synonyms: typesense down'));

        $this->collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->collectionManager->expects(self::once())->method('deleteCollection')->with('rar_product_de_v2');

        $this->expectException(ApplierFailedException::class);

        $this->buildSut()->reindex('product');
    }

    public function test_failure_after_the_swap_keeps_the_new_collection(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->method('finishReindex')->willThrowException(new \RuntimeException('cleanup failed'));

        $this->collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->collectionManager->expects(self::never())->method('deleteCollection');

        $this->expectException(\RuntimeException::class);

        $this->buildSut()->reindex('product');
    }

    public function test_failed_orphan_cleanup_still_rethrows_build_error(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willThrowException(new \RuntimeException('import failed'));
        $this->collectionManager->method('deleteCollection')->willThrowException(new \RuntimeException('typesense down'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('import failed');

        $this->buildSut()->reindex('product');
    }

    public function test_full_reindex_without_zero_downtime_creates_missing_collection(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);
        $this->collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->collectionManager->method('collectionExists')->with('rar_product_de')->willReturn(false);

        $this->collectionManager->expects(self::once())
            ->method('createCollection')
            ->with('rar_product_de', [
                'name' => 'rar_product_de',
                'fields' => [['name' => 'title', 'type' => 'string']],
            ]);
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::never())->method('startReindex');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::once())
            ->method('import')
            ->with('rar_product_de', self::anything(), 3)
            ->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product');
    }

    public function test_full_reindex_creates_collection_with_indexer_collection_settings(): void
    {
        $this->useIndexerWithCollectionSettings();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);
        $this->collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->collectionManager->method('collectionExists')->willReturn(false);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->collectionManager->expects(self::once())
            ->method('createCollection')
            ->with('rar_product_de', [
                'name' => 'rar_product_de',
                'fields' => [['name' => 'children', 'type' => 'object[]']],
                'enable_nested_fields' => true,
            ]);

        $this->buildSut()->reindex('product');
    }

    public function test_zero_downtime_reindex_builds_collection_with_indexer_collection_settings(): void
    {
        $this->useIndexerWithCollectionSettings();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::once())
            ->method('startReindex')
            ->with('product', 'de', [
                'fields' => [['name' => 'children', 'type' => 'object[]']],
                'enable_nested_fields' => true,
            ], 3)
            ->willReturn('rar_product_de_v2');

        $this->buildSut()->reindex('product');
    }

    public function test_reindex_skips_inactive_and_disabled_stores(): void
    {
        $this->storeRepository = $this->createStub(StoreRepositoryInterface::class);
        $this->storeRepository->method('getList')->willReturn([
            $this->createStore(0, 'admin', true),
            $this->createStore(3, 'de', true),
            $this->createStore(4, 'fr', false),
            $this->createStore(5, 'nl', true),
        ]);
        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->config->method('isEnabled')->willReturnCallback(
            static fn (?int $storeId = null): bool => $storeId !== 5,
        );
        $this->config->method('isEntityIndexingEnabled')->willReturn(true);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);

        $this->collectionManager->method('collectionExists')->willReturn(true);
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::once())
            ->method('import')
            ->with('rar_product_de', self::anything(), 3)
            ->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product');
    }

    public function test_reindex_indexes_store_enabled_when_default_scope_is_disabled(): void
    {
        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->config->method('isEnabled')->willReturnCallback(
            static fn (?int $storeId = null): bool => $storeId === 3,
        );
        $this->config->method('isEntityIndexingEnabled')->willReturn(true);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);

        $this->collectionManager->method('collectionExists')->willReturn(true);
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::once())
            ->method('import')
            ->with('rar_product_de', self::anything(), 3)
            ->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product');
    }

    public function test_reindex_all_reindexes_every_registered_entity_type(): void
    {
        $indexer = $this->createMock(EntityIndexerInterface::class);
        $this->configureIndexer($indexer);
        $category = $this->createMock(EntityIndexerInterface::class);
        $category->method('getSchemaFields')->willReturn([]);
        $category->method('buildDocuments')->willReturn([]);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);
        $this->collectionManager->method('collectionExists')->willReturn(true);
        $sut = $this->buildSut(new EntityIndexerPool(['product' => $indexer, 'category' => $category]));

        $indexer->expects(self::once())->method('buildDocuments');
        $category->expects(self::once())->method('buildDocuments');
        $this->batchImportService->method('import')->willReturn(['success' => 0, 'failed' => 0, 'total' => 0]);

        $sut->reindexAll();
    }

    public function test_reindex_emulates_store_and_stops_on_exception(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);
        $this->collectionManager->method('collectionExists')->willReturn(true);
        $this->emulation = $this->createMock(Emulation::class);
        $this->emulation->expects(self::once())
            ->method('startEnvironmentEmulation')
            ->with(3, Area::AREA_FRONTEND, true);
        $this->emulation->expects(self::once())->method('stopEnvironmentEmulation');
        $this->batchImportService->method('import')->willThrowException(new \RuntimeException('boom'));

        $this->expectException(\RuntimeException::class);

        $this->buildSut()->reindex('product');
    }

    public function test_partial_reindex_deletes_product_removed_from_store_website(): void
    {
        $store = $this->createStore(8, 'nl', true);
        $this->storeRepository = $this->createStub(StoreRepositoryInterface::class);
        $this->storeRepository->method('getList')->willReturn([$store]);
        $this->nameResolver = $this->createStub(CollectionNameResolver::class);
        $this->nameResolver->method('resolve')->willReturn('rar_product_nl');
        $this->indexer = $this->createStub(EntityIndexerInterface::class);
        $this->indexer->method('buildDocuments')->willReturn([]);
        $this->indexer->method('getDocumentId')->willReturnCallback(static fn (int $id): string => (string) $id);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturnCallback(
            static function (string $name, iterable $documents): array {
                foreach ($documents as $document) {
                    unset($document);
                }
                return ['success' => 0, 'failed' => 0, 'total' => 0];
            },
        );

        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->expects(self::once())
            ->method('deleteByIds')
            ->with('rar_product_nl', ['9'], 8);

        $this->buildSut()->reindex('product', [9]);
    }

    public function test_full_reindex_of_self_maintained_entity_only_provisions_it(): void
    {
        $indexer = $this->useSelfMaintainedIndexer();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);

        $indexer->expects(self::once())->method('provision')->with(3, 'de');
        $indexer->expects(self::never())->method('buildDocuments');
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::never())->method('startReindex');
        $this->zeroDowntimeService->expects(self::never())->method('finishReindex');
        $this->collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->collectionManager->expects(self::never())->method('createCollection');
        $this->collectionManager->expects(self::never())->method('deleteCollection');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');

        $this->buildSut()->reindex('product');
    }

    public function test_partial_reindex_of_self_maintained_entity_does_nothing(): void
    {
        $indexer = $this->useSelfMaintainedIndexer();

        $indexer->expects(self::never())->method('provision');
        $indexer->expects(self::never())->method('buildDocuments');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');
        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->expects(self::never())->method('deleteByIds');

        $this->buildSut()->reindex('product', [5]);
    }

    private function useSelfMaintainedIndexer(): EntityIndexerInterface&SelfMaintainedEntityInterface&MockObject
    {
        $indexer = $this->createMock(SelfMaintainedEntityIndexer::class);
        $this->indexer = $indexer;

        return $indexer;
    }

    private function useIndexerWithCollectionSettings(): void
    {
        $indexer = $this->createStub(CollectionSettingsEntityIndexer::class);
        $indexer->method('getSchemaFields')->willReturn([['name' => 'children', 'type' => 'object[]']]);
        $indexer->method('getCollectionSettings')->willReturn(['enable_nested_fields' => true]);
        $indexer->method('buildDocuments')->willReturn([['id' => '5']]);
        $this->indexer = $indexer;
    }

    private function createStore(int $id, string $code, bool $active): StoreInterface&Stub
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);
        $store->method('getIsActive')->willReturn($active);

        return $store;
    }

    private function buildSut(?EntityIndexerPool $pool = null): IndexerOrchestrator
    {
        return new IndexerOrchestrator(
            $pool ?? new EntityIndexerPool(['product' => $this->indexer]),
            $this->zeroDowntimeService,
            $this->batchImportService,
            $this->nameResolver,
            $this->config,
            new IndexableStoreResolver($this->storeRepository, $this->config, $this->logger),
            $this->aliasManager,
            $this->collectionManager,
            $this->documentDeleter,
            $this->logger,
            $this->emulation,
            $this->schemaChangeHandler,
            $this->createAppState(),
            $this->lockManager,
            $this->createStub(\RunAsRoot\TypeSense\Model\Indexer\Product\ImportHistory::class),
            $this->pendingUpdates,
        );
    }

    public function test_full_reindex_skips_entity_type_disabled_for_the_store(): void
    {
        $this->useConfigWithEntityIndexingDisabled();

        $indexer = $this->createMock(EntityIndexerInterface::class);
        $this->configureIndexer($indexer);
        $this->indexer = $indexer;
        $indexer->expects(self::never())->method('buildDocuments');
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::never())->method('startReindex');
        $this->collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->collectionManager->expects(self::never())->method('createCollection');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');

        $this->buildSut()->reindex('product');
    }

    public function test_partial_reindex_skips_entity_type_disabled_for_the_store(): void
    {
        $this->useConfigWithEntityIndexingDisabled();

        $indexer = $this->createMock(EntityIndexerInterface::class);
        $this->configureIndexer($indexer);
        $this->indexer = $indexer;
        $indexer->expects(self::never())->method('buildDocuments');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');
        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->expects(self::never())->method('deleteByIds');

        $this->buildSut()->reindex('product', [5]);
    }

    public function test_reindex_all_skips_disabled_entity_types(): void
    {
        $indexer = $this->createMock(EntityIndexerInterface::class);
        $this->configureIndexer($indexer);
        $customer = $this->createMock(EntityIndexerInterface::class);
        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);
        $this->config->method('isEntityIndexingEnabled')->willReturnCallback(
            static fn (string $entityType, ?int $storeId = null): bool => $entityType !== 'customer',
        );
        $this->collectionManager->method('collectionExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $sut = $this->buildSut(new EntityIndexerPool(['product' => $indexer, 'customer' => $customer]));

        $indexer->expects(self::once())->method('buildDocuments');
        $customer->expects(self::never())->method('buildDocuments');
        $customer->expects(self::never())->method('getSchemaFields');

        $sut->reindexAll();
    }

    private function useConfigWithEntityIndexingDisabled(): void
    {
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->config->method('isEntityIndexingEnabled')->with('product', 3)->willReturn(false);
        $this->aliasManager->method('aliasExists')->willReturn(true);
    }

    public function test_schema_change_of_a_zero_downtime_build_is_handled_once_after_all_stores(): void
    {
        $this->useTwoStores();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->method('finishReindex')->willReturnCallback(
            static fn (string $entityType, string $storeCode): bool => $storeCode === 'at',
        );

        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with(['rar_product_at']);

        $this->buildSut()->reindex('product');
    }

    public function test_unchanged_schema_is_not_handled(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->method('finishReindex')->willReturn(false);

        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with([]);

        $this->buildSut()->reindex('product');
    }

    public function test_collection_created_without_zero_downtime_counts_as_a_schema_change(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);
        $this->collectionManager->method('collectionExists')->willReturn(false);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with(['rar_product_de']);

        $this->buildSut()->reindex('product');
    }

    public function test_schema_change_of_an_earlier_store_is_handled_when_a_later_store_fails(): void
    {
        $this->useTwoStores();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_v2');
        $this->batchImportService->method('import')->willReturnOnConsecutiveCalls(
            ['success' => 1, 'failed' => 0, 'total' => 1],
            self::throwException(new \RuntimeException('import failed')),
        );
        $this->zeroDowntimeService->method('finishReindex')->willReturn(true);

        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with(['rar_product_de']);
        $this->expectException(\RuntimeException::class);

        $this->buildSut()->reindex('product');
    }

    public function test_failed_appliers_of_one_store_do_not_stop_the_other_stores(): void
    {
        $this->useTwoStores();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->method('startReindex')->willReturnCallback(
            static fn (string $entityType, string $storeCode): string => "rar_product_{$storeCode}_v2",
        );
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->expects(self::exactly(2))->method('finishReindex')->willReturnCallback(
            static fn (string $entityType, string $storeCode): bool => $storeCode === 'de'
                ? throw new ApplierFailedException('synonyms: typesense down')
                : true,
        );

        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with(['rar_product_at']);
        $this->expectException(ApplierFailedException::class);
        $this->expectExceptionMessage('synonyms: typesense down');

        $this->buildSut()->reindex('product');
    }

    public function test_failed_appliers_of_one_entity_type_do_not_stop_the_other_types_in_a_full_run(): void
    {
        $category = $this->createMock(EntityIndexerInterface::class);
        $category->method('getSchemaFields')->willReturn([]);
        $category->method('buildDocuments')->willReturn([]);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->method('finishReindex')->willReturnCallback(
            static fn (string $entityType): bool => $entityType === 'product'
                ? throw new ApplierFailedException('synonyms: typesense down')
                : false,
        );
        $sut = $this->buildSut(new EntityIndexerPool(['product' => $this->indexer, 'category' => $category]));

        $category->expects(self::once())->method('buildDocuments');
        $this->expectException(ApplierFailedException::class);

        $sut->reindexAll();
    }

    public function test_partial_reindex_never_handles_a_schema_change(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::never())->method('handle');

        $this->buildSut()->reindex('product', [5]);
    }

    public function test_reindex_store_rebuilds_only_that_store(): void
    {
        $this->useTwoStores();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::once())->method('startReindex')
            ->with('product', 'at', self::anything(), 4)
            ->willReturn('rar_product_at_v2');
        $this->zeroDowntimeService->expects(self::once())->method('finishReindex')->willReturn(false);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindexStore('product', 4);
    }

    public function test_reindex_store_skips_a_store_that_is_not_indexable(): void
    {
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::never())->method('startReindex');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->expects(self::never())->method('lock');

        $this->buildSut()->reindexStore('product', 99);
    }

    public function test_a_lock_timeout_never_reports_a_successful_rebuild(): void
    {
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->expects(self::once())->method('lock')
            ->with('typesense_reindex_product_3', 300)
            ->willReturn(false);
        $this->lockManager->expects(self::never())->method('unlock');
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::never())->method('lastId');
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);

        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::never())->method('startReindex');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Timed out waiting to update product');

        $this->buildSut()->reindexStore('product', 3);
    }

    public function test_lock_and_rebuild_mark_are_released_after_a_failed_rebuild(): void
    {
        $unlocked = $this->recordUnlockedNames();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willThrowException(new \RuntimeException('import failed'));

        try {
            $this->buildSut()->reindexStore('product', 3);
            $thrown = null;
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertSame('import failed', $thrown?->getMessage());
        self::assertSame(['typesense_rebuild_product_3', 'typesense_reindex_product_3'], $unlocked->getArrayCopy());
    }

    public function test_store_lock_is_released_when_taking_the_rebuild_mark_fails(): void
    {
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturnCallback(
            static function (string $name): bool {
                if ($name === 'typesense_rebuild_product_3') {
                    throw new \RuntimeException('lock backend down');
                }

                return true;
            },
        );
        $unlocked = $this->recordUnlockedNames();

        try {
            $this->buildSut()->reindexStore('product', 3);
            $thrown = null;
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertSame('lock backend down', $thrown?->getMessage());
        self::assertSame(['typesense_reindex_product_3'], $unlocked->getArrayCopy());
    }

    public function test_rebuild_keeps_its_result_when_releasing_the_rebuild_mark_fails(): void
    {
        $unlocked = new \ArrayObject();
        $this->lockManager->method('unlock')->willReturnCallback(
            static function (string $name) use ($unlocked): bool {
                $unlocked->append($name);
                if ($name === 'typesense_rebuild_product_3') {
                    throw new \Error('lock backend down');
                }

                return true;
            },
        );
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('error')
            ->with('Could not release typesense_rebuild_product_3: lock backend down', self::anything());
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::exactly(2))->method('lastId')->willReturn(0);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->zeroDowntimeService->method('finishReindex')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with(['rar_product_de']);

        $this->buildSut()->reindexStore('product', 3);

        self::assertSame(['typesense_rebuild_product_3', 'typesense_reindex_product_3'], $unlocked->getArrayCopy());
    }

    public function test_full_rebuild_marks_the_store_after_it_got_the_lock(): void
    {
        $locked = [];
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturnCallback(
            static function (string $name, int $timeout) use (&$locked): bool {
                $locked[] = [$name, $timeout];

                return true;
            },
        );
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindexStore('product', 3);

        self::assertSame([['typesense_reindex_product_3', 300], ['typesense_rebuild_product_3', 2]], $locked);
    }

    public function test_full_rebuild_runs_and_leaves_a_mark_it_could_not_take(): void
    {
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturnCallback(
            static fn (string $name): bool => $name !== 'typesense_rebuild_product_3',
        );
        $unlocked = $this->recordUnlockedNames();
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('warning')
            ->with('Could not mark the product rebuild of store de');
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::once())->method('lastId')->with('product', 3)->willReturn(0);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::once())->method('startReindex')->willReturn('rar_product_de_v2');
        $this->zeroDowntimeService->method('finishReindex')->willReturn(false);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindexStore('product', 3);

        self::assertSame(['typesense_reindex_product_3'], $unlocked->getArrayCopy());
    }

    public function test_update_takes_the_store_lock_when_no_rebuild_runs(): void
    {
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->expects(self::once())->method('isLocked')->with('typesense_rebuild_product_3')->willReturn(false);
        $this->lockManager->expects(self::once())->method('lock')->with('typesense_reindex_product_3', 5)->willReturn(true);
        $this->lockManager->expects(self::once())->method('unlock')->with('typesense_reindex_product_3');
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::never())->method('add');
        $this->pendingUpdates->expects(self::once())->method('lastId')->with('product', 3)->willReturn(0);
        $this->pendingUpdates->expects(self::never())->method('getBatch');
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product', [5]);
    }

    public function test_update_of_a_store_that_is_rebuilt_is_noted_instead_of_written(): void
    {
        $events = $this->recordMarkChecksAndNotes(true, true, true);
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');

        $this->buildSut()->reindex('product', [5, 6]);

        self::assertSame(
            ['checked typesense_rebuild_product_3', 'noted product/3: 5,6', 'checked typesense_rebuild_product_3'],
            $events->getArrayCopy(),
        );
    }

    public function test_update_notes_only_the_store_that_is_rebuilt_and_writes_the_others(): void
    {
        $this->useTwoStores();
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('isLocked')->willReturnCallback(
            static fn (string $name): bool => $name === 'typesense_rebuild_product_3',
        );
        $this->lockManager->method('lock')->willReturn(true);
        $unlocked = $this->recordUnlockedNames();
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::once())->method('add')->with('product', 3, [5]);
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::once())->method('import')
            ->with('rar_product_at', self::anything(), 4)
            ->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product', [5]);

        self::assertSame(['typesense_reindex_product_4'], $unlocked->getArrayCopy());
    }

    public function test_update_looks_at_the_mark_again_after_noting_and_writes_the_store_itself_when_it_is_gone(): void
    {
        $events = $this->recordMarkChecksAndNotes(true, true, false);
        $this->recordBuiltEntityIds($events);
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product', [5]);

        self::assertSame(
            [
                'checked typesense_rebuild_product_3',
                'noted product/3: 5',
                'checked typesense_rebuild_product_3',
                'lock typesense_reindex_product_3',
                'built 5',
                'unlock typesense_reindex_product_3',
            ],
            $events->getArrayCopy(),
        );
    }

    public function test_update_that_waits_for_the_store_notes_its_entities_once_a_rebuild_shows_up(): void
    {
        $events = $this->recordMarkChecksAndNotes(false, false, true, true);
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');

        $this->buildSut()->reindex('product', [5]);

        self::assertSame(
            [
                'checked typesense_rebuild_product_3',
                'waited 5 s for typesense_reindex_product_3',
                'checked typesense_rebuild_product_3',
                'noted product/3: 5',
                'checked typesense_rebuild_product_3',
            ],
            $events->getArrayCopy(),
        );
    }

    public function test_update_that_never_gets_the_store_times_out_after_five_minutes(): void
    {
        $waited = new \ArrayObject();
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('isLocked')->willReturn(false);
        $this->lockManager->method('lock')->willReturnCallback(
            static function (string $name, int $timeout) use ($waited): bool {
                $waited->append($timeout);

                return false;
            },
        );
        $unlocked = $this->recordUnlockedNames();
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::never())->method('add');
        $this->pendingUpdates->expects(self::never())->method('lastId');

        try {
            $this->buildSut()->reindex('product', [5]);
            $thrown = null;
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertSame('Timed out waiting to update product for store de', $thrown?->getMessage());
        self::assertSame(300, array_sum($waited->getArrayCopy()));
        self::assertSame([5], array_values(array_unique($waited->getArrayCopy())));
        self::assertSame([], $unlocked->getArrayCopy());
    }

    public function test_update_applies_one_batch_of_the_pending_updates_of_its_store_before_it_releases_the_lock(): void
    {
        $events = $this->recordLockEvents();
        $this->recordBuiltEntityIds($events);
        $this->usePendingUpdates($events, [[7, 8], [9]]);
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product', [5]);

        self::assertSame(
            [
                'lock typesense_reindex_product_3',
                'built 5',
                'read 500 pending of product/3 up to 41',
                'built 7,8',
                'removed product/3: 7,8 up to 41',
                'unlock typesense_reindex_product_3',
            ],
            $events->getArrayCopy(),
        );
    }

    public function test_pending_batch_that_fails_is_logged_and_dropped_without_failing_the_update(): void
    {
        $events = $this->recordLockEvents();
        $this->recordBuiltEntityIds($events);
        $this->usePendingUpdates($events, [[7, 8]]);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('error')->with(
            'Dropped pending product updates of store de: import failed',
            self::callback(static fn (array $context): bool => $context['entity_ids'] === [7, 8]),
        );
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->failImports(2);

        $this->buildSut()->reindex('product', [5]);

        self::assertSame(
            [
                'lock typesense_reindex_product_3',
                'built 5',
                'read 500 pending of product/3 up to 41',
                'built 7,8',
                'removed product/3: 7,8 up to 41',
                'unlock typesense_reindex_product_3',
            ],
            $events->getArrayCopy(),
        );
    }

    public function test_error_while_applying_pending_updates_does_not_fail_the_update(): void
    {
        $events = $this->recordLockEvents();
        $this->usePendingUpdates($events, [[7]]);
        $this->indexer = $this->createStub(EntityIndexerInterface::class);
        $this->indexer->method('getDocumentId')->willReturnCallback(static fn (int $id): string => (string) $id);
        $this->indexer->method('buildDocuments')->willReturnCallback(
            static function (array $entityIds): array {
                if ($entityIds === [7]) {
                    throw new \TypeError('broken document');
                }

                return [['id' => '5']];
            },
        );
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('error')
            ->with('Dropped pending product updates of store de: broken document', self::anything());
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product', [5]);

        self::assertContains('removed product/3: 7 up to 41', $events->getArrayCopy());
        self::assertSame('unlock typesense_reindex_product_3', $events->getArrayCopy()[count($events) - 1]);
    }

    public function test_pending_updates_that_cannot_be_removed_end_the_run_without_failing_the_rebuild(): void
    {
        $batchReads = new \ArrayObject();
        $unlocked = $this->recordUnlockedNames();
        $this->pendingUpdates->method('lastId')->willReturn(41);
        $this->pendingUpdates->method('getBatch')->willReturnCallback(
            static function () use ($batchReads): array {
                $batchReads->append(true);

                return [7];
            },
        );
        $this->pendingUpdates->method('remove')->willThrowException(new \RuntimeException('deadlock'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::exactly(2))->method('error')
            ->with('Could not apply pending product updates of store de: deadlock', self::anything());
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindexStore('product', 3);

        self::assertCount(2, $batchReads);
        self::assertSame(['typesense_rebuild_product_3', 'typesense_reindex_product_3'], $unlocked->getArrayCopy());
    }

    public function test_mark_and_pending_updates_belong_to_the_entity_type(): void
    {
        $events = $this->recordMarkChecksAndNotes(true, true, true);
        $pool = new EntityIndexerPool(['category' => $this->indexer]);

        $this->buildSut($pool)->reindex('category', [5]);

        self::assertSame(['checked typesense_rebuild_category_3', 'noted category/3: 5', 'checked typesense_rebuild_category_3'], $events->getArrayCopy());
    }

    public function test_unreadable_pending_updates_do_not_fail_the_update(): void
    {
        $unlocked = $this->recordUnlockedNames();
        $this->pendingUpdates->method('lastId')->willThrowException(new \RuntimeException('table is missing'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('error')
            ->with('Could not apply pending product updates of store de: table is missing', self::anything());
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product', [5]);

        self::assertSame(['typesense_reindex_product_3'], $unlocked->getArrayCopy());
    }

    public function test_failed_update_leaves_the_pending_updates_alone(): void
    {
        $unlocked = $this->recordUnlockedNames();
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::never())->method('lastId');
        $this->pendingUpdates->expects(self::never())->method('remove');
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->failImports(1);

        try {
            $this->buildSut()->reindex('product', [5]);
            $thrown = null;
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertSame('import failed', $thrown?->getMessage());
        self::assertSame(['typesense_reindex_product_3'], $unlocked->getArrayCopy());
    }

    public function test_rebuild_applies_the_pending_updates_before_and_after_it_releases_the_mark(): void
    {
        $events = $this->recordLockEvents();
        $this->recordBuiltEntityIds($events);
        $this->usePendingUpdates($events, [[7, 8]], [[9]]);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->zeroDowntimeService->method('finishReindex')->willReturnCallback(
            static function () use ($events): bool {
                $events->append('swapped');

                return false;
            },
        );
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindexStore('product', 3);

        self::assertSame(
            [
                'lock typesense_reindex_product_3',
                'lock typesense_rebuild_product_3',
                'built ',
                'swapped',
                'read 500 pending of product/3 up to 41',
                'built 7,8',
                'removed product/3: 7,8 up to 41',
                'read 500 pending of product/3 up to 41',
                'unlock typesense_rebuild_product_3',
                'read 500 pending of product/3 up to 42',
                'built 9',
                'removed product/3: 9 up to 42',
                'read 500 pending of product/3 up to 42',
                'unlock typesense_reindex_product_3',
            ],
            $events->getArrayCopy(),
        );
    }

    public function test_rebuild_goes_on_with_the_next_batch_after_a_failed_one_while_the_mark_is_set(): void
    {
        $events = $this->recordLockEvents();
        $this->recordBuiltEntityIds($events);
        $this->usePendingUpdates($events, [[7, 8], [9]]);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('error')->with(
            'Dropped pending product updates of store de: import failed',
            self::callback(static fn (array $context): bool => $context['entity_ids'] === [7, 8]),
        );
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->failImports(2);

        $this->buildSut()->reindexStore('product', 3);

        self::assertSame(
            [
                'lock typesense_reindex_product_3',
                'lock typesense_rebuild_product_3',
                'built ',
                'read 500 pending of product/3 up to 41',
                'built 7,8',
                'removed product/3: 7,8 up to 41',
                'read 500 pending of product/3 up to 41',
                'built 9',
                'removed product/3: 9 up to 41',
                'read 500 pending of product/3 up to 41',
                'unlock typesense_rebuild_product_3',
                'unlock typesense_reindex_product_3',
            ],
            $events->getArrayCopy(),
        );
    }

    public function test_rebuild_without_pending_updates_writes_nothing_after_the_swap(): void
    {
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::exactly(2))->method('lastId')->with('product', 3)->willReturn(0);
        $this->pendingUpdates->expects(self::never())->method('getBatch');
        $this->pendingUpdates->expects(self::never())->method('remove');
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::once())->method('import')
            ->with('rar_product_de_v2', self::anything(), 3)
            ->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindexStore('product', 3);
    }

    public function test_failed_rebuild_still_applies_the_pending_updates_to_the_live_collection_and_rethrows(): void
    {
        $imported = new \ArrayObject();
        $events = $this->recordLockEvents();
        $this->usePendingUpdates($events, [[7]]);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturnCallback(
            static function (string $collectionName) use ($imported): array {
                $imported->append($collectionName);
                if ($collectionName === 'rar_product_de_v2') {
                    throw new \RuntimeException('import failed');
                }

                return ['success' => 1, 'failed' => 0, 'total' => 1];
            },
        );

        try {
            $this->buildSut()->reindexStore('product', 3);
            $thrown = null;
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertSame('import failed', $thrown?->getMessage());
        self::assertSame(['rar_product_de_v2', 'rar_product_de'], $imported->getArrayCopy());
        self::assertContains('removed product/3: 7 up to 41', $events->getArrayCopy());
        self::assertSame('unlock typesense_reindex_product_3', $events->getArrayCopy()[count($events) - 1]);
    }

    public function test_pending_updates_that_fail_after_a_rebuild_are_dropped_and_keep_its_result(): void
    {
        $events = $this->recordLockEvents();
        $this->usePendingUpdates($events, [[7]]);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('error')
            ->with('Dropped pending product updates of store de: import failed', self::anything());
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->zeroDowntimeService->method('finishReindex')->willReturn(true);
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->failImports(2);
        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with(['rar_product_de']);

        $this->buildSut()->reindexStore('product', 3);

        self::assertContains('removed product/3: 7 up to 41', $events->getArrayCopy());
        self::assertSame(
            ['unlock typesense_rebuild_product_3', 'unlock typesense_reindex_product_3'],
            array_values(array_filter(
                $events->getArrayCopy(),
                static fn (string $event): bool => str_starts_with($event, 'unlock'),
            )),
        );
    }

    public function test_rebuild_that_could_not_take_the_mark_applies_the_pending_updates_once(): void
    {
        $events = new \ArrayObject();
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturnCallback(
            static fn (string $name): bool => $name !== 'typesense_rebuild_product_3',
        );
        $this->recordBuiltEntityIds($events);
        $this->usePendingUpdates($events, [[7]]);
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindexStore('product', 3);

        self::assertSame(
            [
                'built ',
                'read 500 pending of product/3 up to 41',
                'built 7',
                'removed product/3: 7 up to 41',
                'read 500 pending of product/3 up to 41',
            ],
            $events->getArrayCopy(),
        );
    }

    public function test_repair_of_a_store_that_is_rebuilt_is_left_to_the_rebuild(): void
    {
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('isLocked')->willReturn(true);
        $this->pendingUpdates = $this->createMock(PendingUpdates::class);
        $this->pendingUpdates->expects(self::once())->method('add')->with('product', 3, [5]);
        $this->batchImportService = $this->createMock(BatchImportService::class);
        $this->batchImportService->expects(self::never())->method('import');

        $this->buildSut()->repairProducts(3, [5]);
    }

    public function test_full_reindex_of_all_stores_locks_each_store(): void
    {
        $this->useTwoStores();
        $locked = [];
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturnCallback(
            static function (string $name, int $timeout) use (&$locked): bool {
                $locked[] = $name;
                return true;
            },
        );
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->expects(self::exactly(2))->method('startReindex')
            ->willReturnOnConsecutiveCalls('rar_product_de_v2', 'rar_product_at_v2');
        $this->zeroDowntimeService->method('finishReindex')->willReturn(false);
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);

        $this->buildSut()->reindex('product');

        self::assertSame(
            [
                'typesense_reindex_product_3',
                'typesense_rebuild_product_3',
                'typesense_reindex_product_4',
                'typesense_rebuild_product_4',
            ],
            $locked,
        );
    }

    public function test_full_provisioning_of_a_self_maintained_entity_takes_the_lock(): void
    {
        $indexer = $this->useSelfMaintainedIndexer();
        $locked = [];
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturnCallback(
            static function (string $name, int $timeout) use (&$locked): bool {
                $locked[] = [$name, $timeout];

                return true;
            },
        );
        $unlocked = $this->recordUnlockedNames();

        $indexer->expects(self::once())->method('provision')->with(3, 'de');

        $this->buildSut()->reindexStore('product', 3);

        self::assertSame([['typesense_reindex_product_3', 300], ['typesense_rebuild_product_3', 2]], $locked);
        self::assertSame(['typesense_rebuild_product_3', 'typesense_reindex_product_3'], $unlocked->getArrayCopy());
    }

    public function test_schema_change_of_one_store_is_handled_for_that_store(): void
    {
        $this->useTwoStores();
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_at_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->method('finishReindex')->willReturn(true);

        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with(['rar_product_at']);

        $this->buildSut()->reindexStore('product', 4);
    }

    public function test_unchanged_schema_of_one_store_does_not_clean_the_page_cache(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->method('finishReindex')->willReturn(false);

        $this->schemaChangeHandler = $this->createMock(SchemaChangeHandler::class);
        $this->schemaChangeHandler->expects(self::once())->method('handle')->with([]);

        $this->buildSut()->reindexStore('product', 3);
    }

    public function test_reindex_store_rethrows_failed_appliers(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService->method('startReindex')->willReturn('rar_product_de_v2');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 0, 'total' => 1]);
        $this->zeroDowntimeService->method('finishReindex')->willThrowException(new ApplierFailedException('applier'));

        $this->expectException(ApplierFailedException::class);

        $this->buildSut()->reindexStore('product', 3);
    }

    /**
     * Keeps the lock behaviour of the current lock manager when that is a stub with its own lock() callback.
     */
    private function recordUnlockedNames(): \ArrayObject
    {
        $unlocked = new \ArrayObject();
        $this->lockManager->method('unlock')->willReturnCallback(
            static function (string $name) use ($unlocked): bool {
                $unlocked->append($name);

                return true;
            },
        );

        return $unlocked;
    }

    /**
     * Keeps the lock behaviour of the current lock manager, as recordUnlockedNames() does.
     */
    private function recordLockEvents(): \ArrayObject
    {
        $events = new \ArrayObject();
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturnCallback(
            static function (string $name) use ($events): bool {
                $events->append("lock {$name}");

                return true;
            },
        );
        $this->lockManager->method('unlock')->willReturnCallback(
            static function (string $name) use ($events): bool {
                $events->append("unlock {$name}");

                return true;
            },
        );

        return $events;
    }

    /**
     * Each mark check is one look at the mark. The lock manager records them together with the noted entities.
     */
    private function recordMarkChecksAndNotes(bool $storeIsFree, bool ...$markChecks): \ArrayObject
    {
        $events = new \ArrayObject();
        $remainingChecks = new \ArrayObject($markChecks);
        $this->lockManager = $this->createStub(LockManagerInterface::class);
        $this->lockManager->method('isLocked')->willReturnCallback(
            static function (string $name) use ($events, $remainingChecks): bool {
                $events->append("checked {$name}");
                $checks = $remainingChecks->getArrayCopy();
                $marked = array_shift($checks);
                $remainingChecks->exchangeArray($checks);
                self::assertNotNull($marked, 'The mark was checked more often than expected.');

                return $marked;
            },
        );
        $this->lockManager->method('lock')->willReturnCallback(
            static function (string $name, int $timeout) use ($events, $storeIsFree): bool {
                $events->append($storeIsFree ? "lock {$name}" : "waited {$timeout} s for {$name}");

                return $storeIsFree;
            },
        );
        $this->lockManager->method('unlock')->willReturnCallback(
            static function (string $name) use ($events): bool {
                $events->append("unlock {$name}");

                return true;
            },
        );
        $this->pendingUpdates = $this->createStub(PendingUpdates::class);
        $this->pendingUpdates->method('add')->willReturnCallback(
            static function (string $entityType, int $storeId, array $entityIds) use ($events): void {
                $events->append("noted {$entityType}/{$storeId}: " . implode(',', $entityIds));
            },
        );

        return $events;
    }

    /**
     * Each argument holds the batches that one run over the pending updates finds. The first run reads up to
     * ID 41, the next one up to 42, and a run without batches finds nothing noted.
     *
     * @param list<list<int>> ...$batchesPerRun
     */
    private function usePendingUpdates(\ArrayObject $events, array ...$batchesPerRun): void
    {
        $runs = new \ArrayObject($batchesPerRun);
        $batches = new \ArrayObject();
        $lastId = new \ArrayObject([40]);
        $this->pendingUpdates = $this->createStub(PendingUpdates::class);
        $this->pendingUpdates->method('lastId')->willReturnCallback(
            static function () use ($runs, $batches, $lastId): int {
                $remainingRuns = $runs->getArrayCopy();
                $batches->exchangeArray(array_shift($remainingRuns) ?? []);
                $runs->exchangeArray($remainingRuns);
                if (count($batches) === 0) {
                    return 0;
                }
                $lastId[0]++;

                return $lastId[0];
            },
        );
        $this->pendingUpdates->method('getBatch')->willReturnCallback(
            static function (string $entityType, int $storeId, int $upTo, int $size) use ($events, $batches): array {
                $events->append("read {$size} pending of {$entityType}/{$storeId} up to {$upTo}");

                return $batches->getArrayCopy()[0] ?? [];
            },
        );
        $this->pendingUpdates->method('remove')->willReturnCallback(
            static function (
                string $entityType,
                int $storeId,
                array $entityIds,
                int $upTo,
            ) use ($events, $batches): void {
                $events->append("removed {$entityType}/{$storeId}: " . implode(',', $entityIds) . " up to {$upTo}");
                $batches->exchangeArray(array_slice($batches->getArrayCopy(), 1));
            },
        );
    }

    private function recordBuiltEntityIds(\ArrayObject $events): void
    {
        $this->indexer = $this->createStub(EntityIndexerInterface::class);
        $this->indexer->method('getSchemaFields')->willReturn([['name' => 'title', 'type' => 'string']]);
        $this->indexer->method('getDocumentId')->willReturnCallback(static fn (int $id): string => (string) $id);
        $this->indexer->method('buildDocuments')->willReturnCallback(
            static function (array $entityIds) use ($events): array {
                $events->append('built ' . implode(',', $entityIds));
                $documents = [];
                foreach ($entityIds as $entityId) {
                    $documents[] = ['id' => (string) $entityId];
                }

                return $documents;
            },
        );
    }

    private function failImports(int ...$failingImports): void
    {
        $imports = new \ArrayObject();
        $this->batchImportService->method('import')->willReturnCallback(
            static function () use ($imports, $failingImports): array {
                $imports->append(true);
                if (in_array(count($imports), $failingImports, true)) {
                    throw new \RuntimeException('import failed');
                }

                return ['success' => 1, 'failed' => 0, 'total' => 1];
            },
        );
    }

    private function useTwoStores(): void
    {
        $this->storeRepository = $this->createStub(StoreRepositoryInterface::class);
        $this->storeRepository->method('getList')->willReturn([
            $this->createStore(3, 'de', true),
            $this->createStore(4, 'at', true),
        ]);
        $this->nameResolver = $this->createStub(CollectionNameResolver::class);
        $this->nameResolver->method('resolve')->willReturnCallback(
            static fn (string $entityType, string $storeCode): string => "rar_{$entityType}_{$storeCode}",
        );
    }

    public function test_rejected_rows_abort_the_swap_and_discard_the_staging_collection(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(true);
        $this->zeroDowntimeService = $this->createMock(ZeroDowntimeService::class);
        $this->zeroDowntimeService->method('startReindex')->willReturn('staging');
        $this->batchImportService->method('import')->willReturn(['success' => 1, 'failed' => 1, 'total' => 2]);
        $this->collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->collectionManager->expects(self::once())->method('deleteCollection')->with('staging');
        $this->zeroDowntimeService->expects(self::never())->method('finishReindex');
        $this->expectExceptionMessage('rejected 1 of 2');
        $this->buildSut()->reindex('product');
    }

    public function test_rejected_partial_is_retryable_and_never_deletes(): void
    {
        $this->aliasManager->method('aliasExists')->willReturn(true);
        $this->batchImportService->method('import')->willReturn(['success' => 0, 'failed' => 1, 'total' => 1]);
        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->expects(self::never())->method('deleteByIds');
        $this->expectExceptionMessage('rejected 1 of 1');
        $this->buildSut()->reindex('product', [5]);
    }

    public function test_plain_rebuild_only_deletes_documents_missing_from_a_successful_scan(): void
    {
        $this->config->method('isZeroDowntimeEnabled')->willReturn(false);
        $this->collectionManager->method('collectionExists')->willReturn(true);
        $this->documentDeleter = $this->createMock(DocumentDeleter::class);
        $this->documentDeleter->method('existingIds')->willReturn([1 => true, 5 => true]);
        $this->batchImportService->method('import')->willReturnCallback(static function ($name, iterable $docs) {
            self::assertSame([['id' => '5']], iterator_to_array($docs));
            return ['success' => 1, 'failed' => 0, 'total' => 1];
        });
        $this->documentDeleter->expects(self::once())->method('deleteByIds')->with(self::anything(), [1], 3);
        $this->buildSut()->reindex('product');
    }

    private function createAppState(): \Magento\Framework\App\State
    {
        $appState = $this->createStub(\Magento\Framework\App\State::class);
        $appState->method('emulateAreaCode')->willReturnCallback(
            static fn (string $areaCode, callable $callback, array $params = []) => $callback(...$params),
        );

        return $appState;
    }
}

/**
 * createMockForIntersectionOfInterfaces() needs PHPUnit 10+, but Magento 2.4.7 ships PHPUnit 9.6,
 * so the intersections are declared as interfaces of their own.
 */
interface SelfMaintainedEntityIndexer extends EntityIndexerInterface, SelfMaintainedEntityInterface
{
}

interface CollectionSettingsEntityIndexer extends EntityIndexerInterface, CollectionSettingsProviderInterface
{
}
