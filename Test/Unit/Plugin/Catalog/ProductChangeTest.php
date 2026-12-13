<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Plugin\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;
use RunAsRoot\TypeSense\Plugin\Catalog\MassAttributeChange;
use RunAsRoot\TypeSense\Plugin\Catalog\ProductChange;
use RunAsRoot\TypeSense\Plugin\Catalog\ProductWrite;

final class ProductChangeTest extends TestCase
{
    public function test_resource_writes_batch_product_commit_callbacks_with_price_updates(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn('7');
        $resource = $this->createStub(ProductResource::class);
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->method('isScheduled')->willReturn(false);
        $indexer->expects(self::exactly(2))->method('reindexList')->with([7]);
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturn($indexer);
        $changes = new ProductChanges($registry, new NullLogger());
        $callbacks = new ProductChange($changes);
        $writes = new ProductWrite($changes);

        $save = static function (Product $item) use ($changes, $callbacks, $resource) {
            $changes->refresh([7]);
            self::assertNull($callbacks->aroundPriceReindexCallback($item, static fn () => null));
            return $resource;
        };
        $delete = static function (Product $item) use ($callbacks, $resource) {
            self::assertSame($item, $callbacks->aroundAfterDeleteCommit($item, static fn () => $item));
            return $resource;
        };
        self::assertSame($resource, $writes->aroundSave($resource, $save, $product));
        self::assertSame($resource, $writes->aroundDelete($resource, $delete, $product));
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
        $plugin = new MassAttributeChange($changes);
        $write = static function (...$args) use ($changes, $action) {
            self::assertSame([[2, 4], ['price' => 12], 1], $args);
            self::assertTrue($changes->defer([2]));
            return $action;
        };
        self::assertSame($action, $plugin->aroundUpdateAttributes($action, $write, [2, 4], ['price' => 12], 1));
    }
}
