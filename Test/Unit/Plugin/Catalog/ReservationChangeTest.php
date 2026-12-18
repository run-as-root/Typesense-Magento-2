<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Plugin\Catalog;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\InventoryIndexer\Model\Queue\UpdateIndexSalabilityStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;
use RunAsRoot\TypeSense\Plugin\Catalog\ReservationChange;

/** The plugged MSI class exists only in shops with MSI. */
#[Group('msi')]
final class ReservationChangeTest extends TestCase
{
    public function test_only_changed_skus_are_resolved_in_one_batch_including_sold_out_and_numeric_skus(): void
    {
        $resource = $this->createMock(Product::class);
        $resource->expects(self::once())->method('getProductsIdsBySkus')->with(['A', '123'])
            ->willReturn(['A' => 3, 123 => 4]);
        $changes = $this->createMock(ProductChanges::class);
        $changes->expects(self::once())->method('refresh')->with([3, 4]);
        $plugin = new ReservationChange($resource, $changes);
        $subject = $this->createStub(UpdateIndexSalabilityStatus::class);
        self::assertSame([], $plugin->afterExecute($subject, []));
        $result = ['A' => false, 123 => true];
        self::assertSame($result, $plugin->afterExecute($subject, $result));
    }
}
