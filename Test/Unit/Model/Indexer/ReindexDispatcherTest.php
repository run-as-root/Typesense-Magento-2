<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer;

use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\EntityIndexerInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use RunAsRoot\TypeSense\Model\Indexer\IndexerOrchestrator;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;
use RunAsRoot\TypeSense\Queue\Publisher\ReindexPublisher;

final class ReindexDispatcherTest extends TestCase
{
    private ReindexPublisher&MockObject $publisher;
    private TypeSenseConfigInterface&Stub $config;

    protected function setUp(): void
    {
        $this->publisher = $this->createMock(ReindexPublisher::class);
        $this->config = $this->createStub(TypeSenseConfigInterface::class);
    }

    private function createSubject(
        ?IndexerOrchestrator $orchestrator = null,
        ?IndexableStoreResolver $storeResolver = null,
        ?EntityIndexerPool $indexerPool = null,
    ): ReindexDispatcher {
        return new ReindexDispatcher(
            $orchestrator ?? $this->createStub(IndexerOrchestrator::class),
            $this->publisher,
            $this->config,
            $storeResolver ?? $this->createStub(IndexableStoreResolver::class),
            $indexerPool ?? $this->createStub(EntityIndexerPool::class),
        );
    }

    public function test_rebuild_of_all_entities_publishes_one_message_per_entity_and_store(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $storeResolver = $this->createStub(IndexableStoreResolver::class);
        $storeResolver->method('getStores')->willReturn([$this->createStore(1), $this->createStore(2)]);
        $indexerPool = $this->createStub(EntityIndexerPool::class);
        $indexerPool->method('getAll')->willReturn([
            'product' => $this->createStub(EntityIndexerInterface::class),
            'category' => $this->createStub(EntityIndexerInterface::class),
        ]);
        $published = [];
        $this->publisher->expects(self::exactly(4))->method('publish')->willReturnCallback(
            static function (?string $entityType, ?int $storeId, array $entityIds) use (&$published): void {
                $published[] = [$entityType, $storeId, $entityIds];
            },
        );
        $orchestrator = $this->createMock(IndexerOrchestrator::class);
        $orchestrator->expects(self::never())->method('reindexAll');
        $orchestrator->expects(self::never())->method('reindex');

        $this->createSubject($orchestrator, $storeResolver, $indexerPool)->dispatchAll();

        self::assertSame(
            [['product', 1, []], ['product', 2, []], ['category', 1, []], ['category', 2, []]],
            $published,
        );
    }

    public function test_rebuild_of_all_entities_runs_directly_with_the_queue_off(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(false);
        $this->publisher->expects(self::never())->method('publish');
        $orchestrator = $this->createMock(IndexerOrchestrator::class);
        $orchestrator->expects(self::once())->method('reindexAll');

        $this->createSubject($orchestrator)->dispatchAll();
    }

    public function test_full_reindex_publishes_one_message_per_indexable_store(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $storeResolver = $this->createMock(IndexableStoreResolver::class);
        $storeResolver->method('getStores')->with('product')
            ->willReturn([$this->createStore(1), $this->createStore(2)]);
        $published = [];
        $this->publisher->expects(self::exactly(2))->method('publish')->willReturnCallback(
            static function (?string $entityType, ?int $storeId, array $entityIds) use (&$published): void {
                $published[] = [$entityType, $storeId, $entityIds];
            },
        );
        $orchestrator = $this->createMock(IndexerOrchestrator::class);
        $orchestrator->expects(self::never())->method('reindex');

        $this->createSubject($orchestrator, $storeResolver)->dispatch('product');

        self::assertSame([['product', 1, []], ['product', 2, []]], $published);
    }

    public function test_full_reindex_publishes_nothing_when_no_store_is_indexable(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $storeResolver = $this->createStub(IndexableStoreResolver::class);
        $storeResolver->method('getStores')->willReturn([]);
        $this->publisher->expects(self::never())->method('publish');
        $orchestrator = $this->createMock(IndexerOrchestrator::class);
        $orchestrator->expects(self::never())->method('reindex');

        $this->createSubject($orchestrator, $storeResolver)->dispatch('product');
    }

    public function test_partial_update_stays_one_message(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $storeResolver = $this->createMock(IndexableStoreResolver::class);
        $storeResolver->expects(self::never())->method('getStores');
        $this->publisher->expects(self::once())->method('publish')->with('product', null, [4, 5]);

        $this->createSubject(storeResolver: $storeResolver)->dispatch('product', [4, 5]);
    }

    public function test_partial_reindex_is_queued_when_the_queue_is_enabled(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $this->publisher->expects(self::once())->method('publish')->with('category', null, [4, 5]);
        $orchestrator = $this->createMock(IndexerOrchestrator::class);
        $orchestrator->expects(self::never())->method('reindex');

        $this->createSubject($orchestrator)->dispatch('category', [4, 5]);
    }

    public function test_reindex_runs_directly_when_the_queue_is_disabled(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(false);
        $this->publisher->expects(self::never())->method('publish');
        $orchestrator = $this->createMock(IndexerOrchestrator::class);
        $orchestrator->expects(self::exactly(2))->method('reindex')
            ->willReturnCallback(static function (string $type, array $ids = []): void {
                self::assertContains([$type, $ids], [['cms_page', []], ['cms_page', [7]]]);
            });

        $sut = $this->createSubject($orchestrator);
        $sut->dispatch('cms_page');
        $sut->dispatch('cms_page', [7]);
    }

    private function createStore(int $storeId): StoreInterface&Stub
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($storeId);

        return $store;
    }
}
