<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\RatingSignal;

final class RatingSignalTest extends TestCase
{
    public function test_value_is_the_rating_summary_as_a_share_of_100(): void
    {
        $sut = new RatingSignal();

        self::assertEqualsWithDelta(
            0.8,
            $sut->getValue($this->createMock(Product::class), ['rating_summary' => 80], 1),
            0.00001,
        );
    }

    public function test_missing_rating_scores_zero(): void
    {
        $sut = new RatingSignal();

        self::assertSame(0.0, $sut->getValue($this->createMock(Product::class), [], 1));
    }
}
