<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Observer;

use Magento\Catalog\Model\Category;
use Magento\Cms\Model\Page;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Curation\CategoryMerchandisingSync;
use RunAsRoot\TypeSense\Model\VirtualRule\VirtualRuleCacheInvalidator;
use RunAsRoot\TypeSense\Observer\CatalogChange;

final class CatalogChangeTest extends TestCase
{
    public function test_realtime_cms_deletion_reindexes_the_committed_id(): void
    {
        $page = $this->createStub(Page::class);
        $page->method('getId')->willReturn(12);
        $registry = $this->createMock(IndexerRegistry::class);
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->method('isScheduled')->willReturn(false);
        $indexer->expects(self::once())->method('reindexRow')->with(12);
        $registry->method('get')->with('typesense_cms_page')->willReturn($indexer);
        $listener = new CatalogChange(
            $registry,
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(TypeSenseConfigInterface::class),
            $this->createStub(VirtualRuleCacheInvalidator::class),
            $this->createStub(CategoryMerchandisingSync::class),
            $this->createStub(LoggerInterface::class),
        );
        $listener->execute(new Observer(['event' => new Event(['object' => $page])]));
    }

    public function test_move_invalidates_both_parents_even_in_scheduled_mode(): void
    {
        $category = $this->createStub(Category::class);
        $category->method('getId')->willReturn(4);
        $category->method('getParentId')->willReturn(6);
        $registry = $this->createMock(IndexerRegistry::class);
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->method('isScheduled')->willReturn(true);
        $indexer->expects(self::never())->method('reindexRow');
        $registry->method('get')->with('typesense_category')->willReturn($indexer);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $store->method('getCode')->willReturn('default');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([$store]);
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('isEnabled')->with(1)->willReturn(true);
        $invalidator = $this->createStub(VirtualRuleCacheInvalidator::class);
        $ids = [];
        $invalidator->method('invalidate')->willReturnCallback(static function (int $id) use (&$ids): array {
            $ids[] = $id;
            return [10];
        });
        $sync = $this->createMock(CategoryMerchandisingSync::class);
        $sync->expects(self::once())->method('sync')->with(10, 1, 'default');
        $listener = new CatalogChange(
            $registry,
            $stores,
            $config,
            $invalidator,
            $sync,
            $this->createStub(LoggerInterface::class),
        );
        $event = new Event(['name' => 'category_move', 'category' => $category, 'prev_parent_id' => 3]);
        $listener->execute(new Observer(['event' => $event]));
        self::assertEqualsCanonicalizing([4, 6, 3], $ids);
    }
}
