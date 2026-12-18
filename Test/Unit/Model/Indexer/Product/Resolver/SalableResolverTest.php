<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product\Resolver;

use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\Data\StockStatusInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\SalableResolver;

final class SalableResolverTest extends TestCase
{
    private StoreManagerInterface&Stub $storeManager;

    protected function setUp(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(4);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturnMap([[7, $store]]);
    }

    /** @dataProvider stockStatusProvider */
    #[DataProvider('stockStatusProvider')]
    public function test_is_salable_reads_the_stock_status_for_the_website_of_the_store(
        int $status,
        bool $expected,
    ): void {
        $stockRegistry = $this->createMock(StockRegistryInterface::class);
        $stockRegistry->expects(self::once())->method('getStockStatus')->with(35, 4)
            ->willReturn($this->createStockStatus($status));

        $sut = $this->createSubject($stockRegistry);

        self::assertSame($expected, $sut->isSalable($this->createProduct(35), 7));
    }

    /** @return array<string, array{int, bool}> */
    public static function stockStatusProvider(): array
    {
        return [
            'in stock' => [1, true],
            'out of stock' => [0, false],
        ];
    }

    public function test_is_salable_drops_the_cached_status_before_reading(): void
    {
        $calls = [];
        $stockRegistryStorage = $this->createMock(StockRegistryStorage::class);
        $stockRegistryStorage->expects(self::once())->method('removeStockStatus')->with(35)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'remove';
            });
        $stockRegistry = $this->createStub(StockRegistryInterface::class);
        $stockRegistry->method('getStockStatus')
            ->willReturnCallback(function () use (&$calls): StockStatusInterface {
                $calls[] = 'read';

                return $this->createStockStatus(1);
            });

        $this->createSubject($stockRegistry, $stockRegistryStorage)->isSalable($this->createProduct(35), 7);

        self::assertSame(['remove', 'read'], $calls);
    }

    public function test_qty_increment_is_the_configured_increment_of_the_stock_item(): void
    {
        $stockRegistry = $this->createMock(StockRegistryInterface::class);
        $stockRegistry->expects(self::once())->method('getStockItem')->with(35)
            ->willReturn($this->createStockItem(true, 6.0));

        self::assertSame(6.0, $this->createSubject($stockRegistry)->getQtyIncrement($this->createProduct(35), 7));
    }

    public function test_qty_increment_drops_the_cached_stock_item_before_reading(): void
    {
        $calls = [];
        $stockRegistryStorage = $this->createMock(StockRegistryStorage::class);
        $stockRegistryStorage->expects(self::once())->method('removeStockItem')->with(35)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'remove';
            });
        $stockRegistry = $this->createStub(StockRegistryInterface::class);
        $stockRegistry->method('getStockItem')
            ->willReturnCallback(function () use (&$calls): StockItemInterface {
                $calls[] = 'read';

                return $this->createStockItem(true, 6.0);
            });

        $this->createSubject($stockRegistry, $stockRegistryStorage)->getQtyIncrement($this->createProduct(35), 7);

        self::assertSame(['remove', 'read'], $calls);
    }

    public function test_qty_increment_is_one_when_increments_are_disabled(): void
    {
        $stockRegistry = $this->createStub(StockRegistryInterface::class);
        $stockRegistry->method('getStockItem')->willReturn($this->createStockItem(false, 6.0));

        self::assertSame(1.0, $this->createSubject($stockRegistry)->getQtyIncrement($this->createProduct(35), 7));
    }

    public function test_qty_increment_is_one_when_the_product_has_no_increment(): void
    {
        // The registry returns an empty stock item for a product without one.
        $stockRegistry = $this->createStub(StockRegistryInterface::class);
        $stockRegistry->method('getStockItem')->willReturn($this->createStockItem(true, 0.0));

        self::assertSame(1.0, $this->createSubject($stockRegistry)->getQtyIncrement($this->createProduct(35), 7));
    }

    private function createSubject(
        StockRegistryInterface $stockRegistry,
        ?StockRegistryStorage $stockRegistryStorage = null,
    ): SalableResolver {
        return new SalableResolver(
            $stockRegistry,
            $stockRegistryStorage ?? $this->createStub(StockRegistryStorage::class),
            $this->storeManager,
        );
    }

    private function createProduct(int $id): Product&Stub
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn((string) $id);

        return $product;
    }

    private function createStockStatus(int $status): StockStatusInterface&Stub
    {
        $stockStatus = $this->createStub(StockStatusInterface::class);
        $stockStatus->method('getStockStatus')->willReturn($status);

        return $stockStatus;
    }

    private function createStockItem(bool $enabled, float $increment): StockItemInterface&Stub
    {
        $stockItem = $this->createStub(StockItemInterface::class);
        $stockItem->method('getEnableQtyIncrements')->willReturn($enabled);
        $stockItem->method('getQtyIncrements')->willReturn($increment);

        return $stockItem;
    }
}
