<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\NewSignal;

final class NewSignalTest extends TestCase
{
    public function test_new_product_scores_one(): void
    {
        $sut = new NewSignal();

        self::assertSame(1.0, $sut->getValue($this->createMock(Product::class), ['is_new' => true], 1));
    }

    public function test_product_that_is_not_new_or_without_flag_scores_zero(): void
    {
        $sut = new NewSignal();
        $product = $this->createMock(Product::class);

        self::assertSame(0.0, $sut->getValue($product, ['is_new' => false], 1));
        self::assertSame(0.0, $sut->getValue($product, [], 1));
    }
}
