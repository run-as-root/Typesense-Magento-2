<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\StockIndexerModeCheck;

final class StockIndexerModeCheckTest extends TestCase
{
    /** @dataProvider modesProvider */
    #[DataProvider('modesProvider')]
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

    /** @return array<string, array{bool, bool, bool}> */
    public static function modesProvider(): array
    {
        return [
            'product scheduled, stock on save' => [true, false, true],
            'product on save, stock scheduled' => [false, true, true],
            'both scheduled' => [true, true, false],
            'both on save' => [false, false, false],
        ];
    }

    private function createIndexer(bool $scheduled): IndexerInterface
    {
        $indexer = $this->createStub(IndexerInterface::class);
        $indexer->method('isScheduled')->willReturn($scheduled);

        return $indexer;
    }
}
