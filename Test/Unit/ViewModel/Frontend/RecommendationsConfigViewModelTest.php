<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\ViewModel\Frontend;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\ViewModel\Frontend\RecommendationsConfigViewModel;

final class RecommendationsConfigViewModelTest extends TestCase
{
    private TypeSenseConfigInterface&Stub $config;
    private StoreManagerInterface&Stub $storeManager;

    protected function setUp(): void
    {
        $this->config                 = $this->createStub(TypeSenseConfigInterface::class);
        $this->storeManager           = $this->createStub(StoreManagerInterface::class);

        $store = $this->createStub(Store::class);
        $store->method('getCode')->willReturn('default');
        $store->method('getId')->willReturn(1);
        $this->storeManager->method('getStore')->willReturn($store);
    }

    private function createSubject(
        ?CollectionNameResolverInterface $collectionNameResolver = null,
    ): RecommendationsConfigViewModel {
        return new RecommendationsConfigViewModel(
            $this->config,
            $this->storeManager,
            $collectionNameResolver ?? $this->createStub(CollectionNameResolverInterface::class),
        );
    }

    public function test_is_enabled_delegates_to_config(): void
    {
        $this->config->method('isRecommendationsEnabled')->willReturn(true);

        self::assertTrue($this->createSubject()->isEnabled());
    }

    public function test_is_enabled_returns_false_when_config_disabled(): void
    {
        $this->config->method('isRecommendationsEnabled')->willReturn(false);

        self::assertFalse($this->createSubject()->isEnabled());
    }

    public function test_get_config_holds_only_what_the_shared_client_does_not_know(): void
    {
        $this->config->method('getRecommendationsLimit')->willReturn(8);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $collectionNameResolver
            ->method('resolve')
            ->with('product', 'default', 1)
            ->willReturn('rar_product_default');
        $product = $this->createStub(ProductInterface::class);
        $product->method('getId')->willReturn(42);

        self::assertSame(
            ['productCollection' => 'rar_product_default', 'productId' => '42', 'limit' => 8, 'currencyRate' => 1.0, 'showPrices' => true],
            $this->createSubject($collectionNameResolver)->getConfig($product),
        );
    }

    public function test_show_prices_follows_can_show_prices(): void
    {
        $collectionNameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $sut = $this->getMockBuilder(RecommendationsConfigViewModel::class)
            ->setConstructorArgs([$this->config, $this->storeManager, $collectionNameResolver])
            ->onlyMethods(['canShowPrices'])
            ->getMock();
        $sut->expects(self::once())->method('canShowPrices')->willReturn(false);

        self::assertFalse($sut->getConfig($this->createStub(ProductInterface::class))['showPrices']);
    }

    public function test_get_json_config_escapes_markup(): void
    {
        $this->config->method('getRecommendationsLimit')->willReturn(6);
        $collectionNameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $collectionNameResolver->method('resolve')->willReturn('</script><b>');
        $product = $this->createStub(ProductInterface::class);
        $product->method('getId')->willReturn(10);

        $json = $this->createSubject($collectionNameResolver)->getJsonConfig($product);

        self::assertStringNotContainsString('<', $json);
        self::assertSame('</script><b>', json_decode($json, true)['productCollection']);
        self::assertSame('10', json_decode($json, true)['productId']);
    }
}
