<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\StockIndexerModeCheck;

final class StockIndexerModeCheckTest extends TestCase
{
    #[TestWith([true, false, true])]
    #[TestWith([false, true, true])]
    #[TestWith([true, true, false])]
    #[TestWith([false, false, false])]
    public function test_reports_whether_the_product_and_stock_indexers_run_in_different_modes(
        bool $productScheduled,
        bool $stockScheduled,
        bool $expected,
    ): void {
        $indexers = $this->createStub(IndexerRegistry::class);
        $indexers->method('get')->willReturnMap([
            ['typesense_product', $this->createIndexer($productScheduled)],
            ['cataloginventory_stock', $this->createIndexer($stockScheduled)],
        ]);

        self::assertSame($expected, (new StockIndexerModeCheck($indexers))->hasDifferentModes());
    }

    private function createIndexer(bool $scheduled): IndexerInterface
    {
        $indexer = $this->createStub(IndexerInterface::class);
        $indexer->method('isScheduled')->willReturn($scheduled);

        return $indexer;
    }
}
