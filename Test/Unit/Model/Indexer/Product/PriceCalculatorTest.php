<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Catalog\Model\Product;
use Magento\Framework\Pricing\Amount\AmountInterface;
use Magento\Framework\Pricing\Price\PriceInterface;
use Magento\Framework\Pricing\PriceInfo\Base as PriceInfo;
use Magento\Store\Model\Store;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\PriceCalculator;
use RunAsRoot\TypeSense\Model\Indexer\Product\PublicPriceContext;

final class PriceCalculatorTest extends TestCase
{
    private PriceCalculator $sut;

    protected function setUp(): void
    {
        $this->sut = new PriceCalculator(new PublicPriceContext());
    }

    public function test_nested_price_lookups_restore_the_session_group_even_on_failure(): void
    {
        $context = new PublicPriceContext();
        $session = new \stdClass();
        $group = static fn () => $context->afterGetCustomerGroupId($session, '2');
        try {
            $context->asGuest(static function () use ($context, $group): float {
                self::assertSame(0.0, $context->asGuest(static fn (): float => (float) $group()));
                self::assertSame(0, $group());
                throw new \RuntimeException('Pricing failed');
            });
            self::fail('Pricing failure expected.');
        } catch (\RuntimeException $error) {
            self::assertSame('Pricing failed', $error->getMessage());
        }
        self::assertSame('2', $group());
    }

    public function test_final_price_is_the_final_price_amount(): void
    {
        self::assertSame(19.9, $this->sut->getFinalPrice($this->createProduct(['final_price' => 19.9])));
    }

    public function test_regular_price_is_the_regular_price_amount(): void
    {
        self::assertSame(24.9, $this->sut->getRegularPrice($this->createProduct(['regular_price' => 24.9])));
    }

    /** @param array<string, float> $amounts */
    private function createProduct(array $amounts): Product&Stub
    {
        $priceInfo = $this->createStub(PriceInfo::class);
        $priceInfo->method('getPrice')->willReturnCallback(
            function (string $code) use ($amounts): PriceInterface {
                $amount = $this->createStub(AmountInterface::class);
                $amount->method('getValue')->willReturn($amounts[$code] ?? 0.0);
                $price = $this->createStub(PriceInterface::class);
                $price->method('getAmount')->willReturn($amount);

                return $price;
            },
        );
        $product = $this->createStub(Product::class);
        $product->method('getStore')->willReturn($this->createStub(Store::class));
        $product->method('getPriceInfo')->willReturn($priceInfo);

        return $product;
    }
}
