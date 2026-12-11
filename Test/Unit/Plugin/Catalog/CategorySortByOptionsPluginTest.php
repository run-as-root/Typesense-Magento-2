<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Plugin\Catalog;

use Magento\Catalog\Model\Category\Attribute\Source\Sortby;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Listing\SortOptionPool;
use RunAsRoot\TypeSense\Plugin\Catalog\CategorySortByOptionsPlugin;

final class CategorySortByOptionsPluginTest extends TestCase
{
    public function test_adds_module_sort_codes_missing_from_magento(): void
    {
        $sut = new CategorySortByOptionsPlugin(new SortOptionPool());

        $result = $sut->afterGetAllOptions($this->createMock(Sortby::class), [
            ['label' => 'Position', 'value' => 'position'],
            ['label' => 'Product Name', 'value' => 'name'],
            ['label' => 'Price', 'value' => 'price'],
        ]);

        self::assertSame(
            ['position', 'name', 'price', 'created_at', 'sales_count', 'rating_summary', 'review_count', 'recommended'],
            array_column($result, 'value'),
        );
        self::assertSame(
            ['Position', 'Product Name', 'Price', 'Newest', 'Best Selling', 'Top Rated', 'Most Reviewed', 'Recommended'],
            array_map('strval', array_column($result, 'label')),
        );
    }

    public function test_keeps_existing_options_untouched(): void
    {
        $sut = new CategorySortByOptionsPlugin(new SortOptionPool());
        $existing = [
            ['label' => 'Position', 'value' => 'position'],
            ['label' => 'Our Newest', 'value' => 'created_at'],
            ['label' => 'Recommended', 'value' => 'recommended'],
        ];

        $result = $sut->afterGetAllOptions($this->createMock(Sortby::class), $existing);

        self::assertSame($existing, array_slice($result, 0, 3));
        self::assertSame(
            ['position', 'created_at', 'recommended', 'price', 'name', 'sales_count', 'rating_summary', 'review_count'],
            array_column($result, 'value'),
        );
    }

    public function test_adds_codes_of_extra_pool_options_once(): void
    {
        $sut = new CategorySortByOptionsPlugin(new SortOptionPool([
            'popular_asc' => ['label' => 'Popular', 'value' => 'popularity:asc', 'code' => 'popularity'],
            'popular_desc' => ['label' => 'Popular desc', 'value' => 'popularity:desc', 'code' => 'popularity'],
        ]));

        $result = $sut->afterGetAllOptions($this->createMock(Sortby::class), []);

        self::assertSame(1, count(array_keys(array_column($result, 'value'), 'popularity', true)));
    }
}
