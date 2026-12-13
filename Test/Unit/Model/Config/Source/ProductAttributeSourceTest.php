<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Config\Source;

use Magento\Catalog\Model\ResourceModel\Product\Attribute\Collection;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\Source\ProductAttributeSource;

final class ProductAttributeSourceTest extends TestCase
{
    public function test_does_not_offer_attributes_named_like_core_document_fields(): void
    {
        $attributes = [];
        $codes = ['is_new', 'in_stock', 'sales_count', 'category_ids', 'children', 'categories_text', 'color'];
        foreach ($codes as $code) {
            $attributes[] = new DataObject([
                'attribute_code' => $code,
                'frontend_label' => ucfirst($code),
                'frontend_input' => 'boolean',
            ]);
        }
        $collection = $this->createStub(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($attributes));
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $options = (new ProductAttributeSource($factory))->toOptionArray();

        self::assertSame(['color'], array_column($options[0]['value'], 'value'));
        self::assertSame('Color (color) — boolean', $options[0]['value'][0]['label']);
    }
}
