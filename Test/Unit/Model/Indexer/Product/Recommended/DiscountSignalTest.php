<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\DiscountSignal;

final class DiscountSignalTest extends TestCase
{
    /** @dataProvider discountProvider */
    #[DataProvider('discountProvider')]
    public function test_value_is_the_discount_share_of_the_regular_price(
        float $finalPrice,
        float $regularPrice,
        float $expected,
    ): void {
        $sut = new DiscountSignal();
        $document = ['final_price' => $finalPrice, 'regular_price' => $regularPrice];

        self::assertEqualsWithDelta($expected, $sut->getValue($this->createMock(Product::class), $document, 1), 0.00001);
    }

    /** @return array<string, array{float, float, float}> */
    public static function discountProvider(): array
    {
        return [
            'quarter off' => [75.0, 100.0, 0.25],
            'rounded to whole percent' => [66.6, 100.0, 0.33],
            'no discount' => [100.0, 100.0, 0.0],
            'final above regular' => [120.0, 100.0, 0.0],
            'regular price zero' => [0.0, 0.0, 0.0],
        ];
    }

    public function test_missing_prices_score_zero(): void
    {
        $sut = new DiscountSignal();

        self::assertSame(0.0, $sut->getValue($this->createMock(Product::class), [], 1));
    }
}
