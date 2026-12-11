<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\SalesSignal;

final class SalesSignalTest extends TestCase
{
    private TypeSenseConfigInterface&MockObject $config;
    private SalesSignal $sut;

    protected function setUp(): void
    {
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('getRecommendedSalesFullScore')->with(2)->willReturn(100);
        $this->sut = new SalesSignal($this->config);
    }

    public function test_value_is_the_share_of_the_full_score(): void
    {
        $value = $this->sut->getValue($this->createMock(Product::class), ['sales_count' => 50], 2);

        self::assertEqualsWithDelta(0.5, $value, 0.00001);
    }

    public function test_value_is_capped_at_one(): void
    {
        self::assertSame(1.0, $this->sut->getValue($this->createMock(Product::class), ['sales_count' => 300], 2));
    }

    public function test_missing_sales_score_zero(): void
    {
        self::assertSame(0.0, $this->sut->getValue($this->createMock(Product::class), [], 2));
    }
}
