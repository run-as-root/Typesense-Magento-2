<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Listing;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Boost\BoostSortBuilder;
use RunAsRoot\TypeSense\Model\Listing\CategoryPositionSortBuilder;
use RunAsRoot\TypeSense\Model\Listing\CollectionFieldProvider;
use RunAsRoot\TypeSense\Model\Search\SearchRequestParamsBuilder;

final class CategoryPositionSortBuilderTest extends TestCase
{
    private function createSubject(
        CollectionFieldProvider $fieldProvider,
        ?BoostSortBuilder $boostSortBuilder = null,
    ): CategoryPositionSortBuilder {
        return new CategoryPositionSortBuilder(
            $fieldProvider,
            $boostSortBuilder ?? $this->createStub(BoostSortBuilder::class),
        );
    }

    public function test_sorts_by_the_category_position_ascending(): void
    {
        $fieldProvider = $this->createMock(CollectionFieldProvider::class);
        $fieldProvider->method('hasField')->with('rar_product_de', 'category_position_42')->willReturn(true);

        $sut = $this->createSubject($fieldProvider);

        self::assertSame('category_position_42:asc', $sut->build(42, 3, 'rar_product_de'));
    }

    public function test_category_boosting_rules_break_ties_after_the_position(): void
    {
        $fieldProvider = $this->createStub(CollectionFieldProvider::class);
        $fieldProvider->method('hasField')->willReturn(true);
        $boostSortBuilder = $this->createMock(BoostSortBuilder::class);
        $boostSortBuilder->method('buildEvalClause')
            ->with(SearchRequestParamsBuilder::CONTEXT_CATEGORY, 3)
            ->willReturn('_eval([(sku:=`a`):10])');

        $sut = $this->createSubject($fieldProvider, $boostSortBuilder);

        self::assertSame(
            'category_position_42:asc,_eval([(sku:=`a`):10]):desc',
            $sut->build(42, 3, 'rar_product_de'),
        );
    }

    public function test_no_position_sort_while_the_collection_has_no_field_for_the_category(): void
    {
        $fieldProvider = $this->createStub(CollectionFieldProvider::class);
        $fieldProvider->method('hasField')->willReturn(false);
        $boostSortBuilder = $this->createMock(BoostSortBuilder::class);
        $boostSortBuilder->expects(self::never())->method('buildEvalClause');

        $sut = $this->createSubject($fieldProvider, $boostSortBuilder);

        self::assertNull($sut->build(42, 3, 'rar_product_de'));
    }
}
