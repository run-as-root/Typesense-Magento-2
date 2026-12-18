<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Plugin\Catalog;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;
use RunAsRoot\TypeSense\Plugin\Catalog\SourceItemChange;

#[Group('msi')]
final class SourceItemChangeTest extends TestCase
{
    public function test_saved_skus_are_resolved_once_in_one_batch_including_numeric_skus(): void
    {
        $resource = $this->createMock(Product::class);
        $resource->expects(self::once())->method('getProductsIdsBySkus')->with(['A', '123'])
            ->willReturn(['A' => 3, 123 => 4]);
        $changes = $this->createMock(ProductChanges::class);
        $changes->expects(self::once())->method('refresh')->with([3, 4]);
        $plugin = new SourceItemChange($resource, $changes);

        $items = [$this->createSourceItem('A'), $this->createSourceItem('123'), $this->createSourceItem('A')];

        self::assertNull($plugin->afterExecute($this->createStub(SourceItemsSaveInterface::class), null, $items));
    }

    public function test_an_empty_save_refreshes_nothing(): void
    {
        $resource = $this->createMock(Product::class);
        $resource->expects(self::never())->method('getProductsIdsBySkus');
        $changes = $this->createMock(ProductChanges::class);
        $changes->expects(self::never())->method('refresh');
        $plugin = new SourceItemChange($resource, $changes);

        self::assertNull($plugin->afterExecute($this->createStub(SourceItemsSaveInterface::class), null, []));
    }

    private function createSourceItem(string $sku): SourceItemInterface
    {
        $sourceItem = $this->createStub(SourceItemInterface::class);
        $sourceItem->method('getSku')->willReturn($sku);

        return $sourceItem;
    }
}
