<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Plugin\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;
use RunAsRoot\TypeSense\Plugin\Catalog\ProductChange;

final class ProductChangeTest extends TestCase
{
    public function test_save_and_delete_forward_committed_ids(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn('7');
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->method('isScheduled')->willReturn(false);
        $indexer->expects(self::exactly(2))->method('reindexList')->with([7]);
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturn($indexer);
        $plugin = new ProductChange(new ProductChanges($registry, new NullLogger()));
        self::assertNull($plugin->aroundPriceReindexCallback($product, static fn () => null));
        self::assertSame($product, $plugin->aroundAfterDeleteCommit($product, static fn () => $product));
    }

    public function test_bulk_edit_preserves_arguments_and_unifies_partial_price_updates(): void
    {
        $action = $this->createStub(Action::class);
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->method('isScheduled')->willReturn(false);
        $indexer->expects(self::once())->method('reindexList')->with([2, 4]);
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturn($indexer);
        $changes = new ProductChanges($registry, new NullLogger());
        $plugin = new ProductChange($changes);
        $write = static function (...$args) use ($changes, $action) {
            self::assertSame([[2, 4], ['price' => 12], 1], $args);
            self::assertTrue($changes->defer([2]));
            return $action;
        };
        self::assertSame($action, $plugin->aroundUpdateAttributes($action, $write, [2, 4], ['price' => 12], 1));
    }
}
