<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Catalog\Helper\Image as ImageHelper;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\ImageResolver;

final class ImageResolverTest extends TestCase
{
    private TypeSenseConfigInterface&Stub $config;

    protected function setUp(): void
    {
        $this->config = $this->createStub(TypeSenseConfigInterface::class);
    }

    private function createSubject(ImageHelper $imageHelper): ImageResolver
    {
        return new ImageResolver($imageHelper, $this->config);
    }

    public function test_image_url_uses_configured_listing_image_id(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getImage')->willReturn('/a/b/shoe.jpg');
        $this->config->method('getListingImageId')->willReturn('category_page_list');
        $imageHelper = $this->createMock(ImageHelper::class);
        $imageHelper->expects(self::once())
            ->method('init')
            ->with($product, 'category_page_list')
            ->willReturnSelf();
        $imageHelper->method('getUrl')->willReturn('https://example.com/media/cache/shoe.jpg');

        $sut = $this->createSubject($imageHelper);

        self::assertSame('https://example.com/media/cache/shoe.jpg', $sut->getImageUrl($product));
    }

    public function test_returns_empty_string_without_image(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getImage')->willReturn('no_selection');
        $imageHelper = $this->createMock(ImageHelper::class);
        $imageHelper->expects(self::never())->method('init');

        self::assertSame('', $this->createSubject($imageHelper)->getImageUrl($product));
    }

    public function test_returns_empty_string_when_helper_fails(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getImage')->willReturn('/a/b/shoe.jpg');
        $this->config->method('getListingImageId')->willReturn('category_page_grid');
        $imageHelper = $this->createStub(ImageHelper::class);
        $imageHelper->method('init')->willThrowException(new \RuntimeException('boom'));

        self::assertSame('', $this->createSubject($imageHelper)->getImageUrl($product));
    }
}
