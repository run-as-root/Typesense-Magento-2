<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product\Resolver;

use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface as MsiStockResolverInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\SalableResolver;

final class SalableResolverTest extends TestCase
{
    private MsiStockResolverInterface&MockObject $msiStockResolver;
    private StoreManagerInterface&MockObject $storeManager;

    protected function setUp(): void
    {
        $this->msiStockResolver = $this->createMock(MsiStockResolverInterface::class);

        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(4);
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getCode')->willReturn('loewen');
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->with(7)->willReturn($store);
        $this->storeManager->method('getWebsite')->with(4)->willReturn($website);

        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(2);
        $this->msiStockResolver->method('execute')
            ->with(SalesChannelInterface::TYPE_WEBSITE, 'loewen')
            ->willReturn($stock);
    }

    private function createSubject(
        ?IsProductSalableInterface $isProductSalable = null,
        ?GetStockItemConfigurationInterface $getStockItemConfiguration = null,
    ): SalableResolver {
        return new SalableResolver(
            $isProductSalable ?? $this->createStub(IsProductSalableInterface::class),
            $this->msiStockResolver,
            $getStockItemConfiguration ?? $this->createStub(GetStockItemConfigurationInterface::class),
            $this->storeManager,
        );
    }

    public function test_is_salable_checks_the_sku_against_the_stock_of_the_store_website(): void
    {
        $isProductSalable = $this->createMock(IsProductSalableInterface::class);
        $isProductSalable->expects(self::once())->method('execute')->with('GIN-070', 2)->willReturn(true);

        $sut = $this->createSubject($isProductSalable);

        self::assertTrue($sut->isSalable($this->createProduct('GIN-070'), 7));
    }

    public function test_stock_is_resolved_once_per_store(): void
    {
        $this->msiStockResolver->expects(self::once())->method('execute');
        $isProductSalable = $this->createStub(IsProductSalableInterface::class);
        $isProductSalable->method('execute')->willReturn(false);

        $sut = $this->createSubject($isProductSalable);
        $sut->isSalable($this->createProduct('A'), 7);
        $sut->isSalable($this->createProduct('B'), 7);
    }

    public function test_qty_increment_is_the_configured_increment_of_the_stock_item(): void
    {
        $getStockItemConfiguration = $this->createMock(GetStockItemConfigurationInterface::class);
        $getStockItemConfiguration->method('execute')->with('GIN-035', 2)
            ->willReturn($this->createConfiguration(true, 6.0));

        $sut = $this->createSubject(getStockItemConfiguration: $getStockItemConfiguration);

        self::assertSame(6.0, $sut->getQtyIncrement($this->createProduct('GIN-035'), 7));
    }

    public function test_qty_increment_is_one_when_increments_are_disabled(): void
    {
        $getStockItemConfiguration = $this->createStub(GetStockItemConfigurationInterface::class);
        $getStockItemConfiguration->method('execute')->willReturn($this->createConfiguration(false, 0.0));

        $sut = $this->createSubject(getStockItemConfiguration: $getStockItemConfiguration);

        self::assertSame(1.0, $sut->getQtyIncrement($this->createProduct('GIN-035'), 7));
    }

    public function test_qty_increment_is_one_when_the_sku_has_no_stock_configuration(): void
    {
        $getStockItemConfiguration = $this->createStub(GetStockItemConfigurationInterface::class);
        $getStockItemConfiguration->method('execute')
            ->willThrowException(new LocalizedException(__('SKU is not assigned to stock')));

        $sut = $this->createSubject(getStockItemConfiguration: $getStockItemConfiguration);

        self::assertSame(1.0, $sut->getQtyIncrement($this->createProduct('GIN-035'), 7));
    }

    private function createProduct(string $sku): Product&Stub
    {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn($sku);

        return $product;
    }

    private function createConfiguration(bool $enabled, float $increment): StockItemConfigurationInterface&Stub
    {
        $configuration = $this->createStub(StockItemConfigurationInterface::class);
        $configuration->method('isEnableQtyIncrements')->willReturn($enabled);
        $configuration->method('getQtyIncrements')->willReturn($increment);

        return $configuration;
    }
}
