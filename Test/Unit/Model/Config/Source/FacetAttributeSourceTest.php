<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Config\Source;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\Source\FacetAttributeSource;
use RunAsRoot\TypeSense\Model\Config\Source\ProductAttributeSource;

final class FacetAttributeSourceTest extends TestCase
{
    public function test_extra_facet_field_in_core_group(): void
    {
        $productAttributeSource = $this->createMock(ProductAttributeSource::class);
        $productAttributeSource->method('toOptionArray')->willReturn([]);
        $sut = new FacetAttributeSource($productAttributeSource, ['is_on_sale' => 'On Sale']);

        $options = $sut->toOptionArray();

        self::assertContains(['value' => 'is_on_sale', 'label' => 'On Sale (is_on_sale)'], $options[0]['value']);
    }
}
