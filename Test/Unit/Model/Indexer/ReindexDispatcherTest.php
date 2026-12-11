<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer;

use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use RunAsRoot\TypeSense\Model\Indexer\IndexerOrchestrator;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;
use RunAsRoot\TypeSense\Queue\Publisher\ReindexPublisher;

final class ReindexDispatcherTest extends TestCase
{
    private IndexerOrchestrator&MockObject $orchestrator;
    private ReindexPublisher&MockObject $publisher;
    private TypeSenseConfigInterface&MockObject $config;
    private IndexableStoreResolver&MockObject $storeResolver;
    private ReindexDispatcher $sut;

    protected function setUp(): void
    {
        $this->orchestrator = $this->createMock(IndexerOrchestrator::class);
        $this->publisher = $this->createMock(ReindexPublisher::class);
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->storeResolver = $this->createMock(IndexableStoreResolver::class);
        $this->sut = new ReindexDispatcher(
            $this->orchestrator,
            $this->publisher,
            $this->config,
            $this->storeResolver,
        );
    }

    public function test_full_reindex_publishes_one_message_per_indexable_store(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $this->storeResolver->method('getStores')->with('product')
            ->willReturn([$this->createStore(1), $this->createStore(2)]);
        $published = [];
        $this->publisher->expects(self::exactly(2))->method('publish')->willReturnCallback(
            static function (?string $entityType, ?int $storeId, array $entityIds) use (&$published): void {
                $published[] = [$entityType, $storeId, $entityIds];
            },
        );
        $this->orchestrator->expects(self::never())->method('reindex');

        $this->sut->dispatch('product');

        self::assertSame([['product', 1, []], ['product', 2, []]], $published);
    }

    public function test_full_reindex_publishes_nothing_when_no_store_is_indexable(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $this->storeResolver->method('getStores')->willReturn([]);
        $this->publisher->expects(self::never())->method('publish');
        $this->orchestrator->expects(self::never())->method('reindex');

        $this->sut->dispatch('product');
    }

    public function test_partial_update_stays_one_message(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $this->storeResolver->expects(self::never())->method('getStores');
        $this->publisher->expects(self::once())->method('publish')->with('product', null, [4, 5]);

        $this->sut->dispatch('product', [4, 5]);
    }

    public function test_partial_reindex_is_queued_when_the_queue_is_enabled(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(true);
        $this->publisher->expects(self::once())->method('publish')->with('category', null, [4, 5]);
        $this->orchestrator->expects(self::never())->method('reindex');

        $this->sut->dispatch('category', [4, 5]);
    }

    public function test_reindex_runs_directly_when_the_queue_is_disabled(): void
    {
        $this->config->method('isQueueEnabled')->willReturn(false);
        $this->publisher->expects(self::never())->method('publish');
        $this->orchestrator->expects(self::exactly(2))->method('reindex')
            ->willReturnCallback(static function (string $type, array $ids = []): void {
                self::assertContains([$type, $ids], [['cms_page', []], ['cms_page', [7]]]);
            });

        $this->sut->dispatch('cms_page');
        $this->sut->dispatch('cms_page', [7]);
    }

    private function createStore(int $storeId): StoreInterface&MockObject
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn($storeId);

        return $store;
    }
}
