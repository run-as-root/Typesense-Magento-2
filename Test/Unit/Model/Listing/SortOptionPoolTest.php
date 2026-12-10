<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Listing;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Listing\SortOptionPool;

final class SortOptionPoolTest extends TestCase
{
    public function test_returns_static_then_extra(): void
    {
        $sut = new SortOptionPool([
            'recommended' => ['label' => 'Recommended', 'value' => 'recommended_score:desc', 'code' => 'recommended_score'],
        ]);

        $keys = array_keys($sut->getOptions());

        self::assertSame('relevance', $keys[0]);
        self::assertSame('recommended', end($keys));
    }

    public function test_extra_cannot_override_static(): void
    {
        $sut = new SortOptionPool([
            'price_asc' => ['label' => 'Cheap', 'value' => 'x', 'code' => 'price'],
        ]);

        self::assertSame('price:asc', $sut->getOptions()['price_asc']['value']);
    }
}
