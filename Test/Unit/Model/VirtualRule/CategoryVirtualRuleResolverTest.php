<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\VirtualRule;

use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CategoryVirtualRuleRepositoryInterface;
use RunAsRoot\TypeSense\Api\Data\CategoryVirtualRuleInterface;
use RunAsRoot\TypeSense\Model\VirtualRule\CategoryVirtualRuleResolver;
use RunAsRoot\TypeSense\Model\VirtualRule\ConditionsToFilterByCompiler;

final class CategoryVirtualRuleResolverTest extends TestCase
{
    private CategoryCollectionFactory&Stub $categoryCollectionFactory;
    private Json&Stub $json;

    protected function setUp(): void
    {
        $this->categoryCollectionFactory = $this->createStub(CategoryCollectionFactory::class);
        $this->json = $this->createStub(Json::class);
    }

    private function createSubject(
        CategoryVirtualRuleRepositoryInterface $ruleRepository,
        ?ConditionsToFilterByCompiler $compiler = null,
    ): CategoryVirtualRuleResolver {
        return new CategoryVirtualRuleResolver(
            $ruleRepository,
            $compiler ?? $this->createStub(ConditionsToFilterByCompiler::class),
            $this->categoryCollectionFactory,
            $this->json,
        );
    }

    private function mockChildIds(array $ids): void
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getAllIds')->willReturn($ids);
        $this->categoryCollectionFactory->method('create')->willReturn($collection);
    }

    public function test_static_category_returns_category_ids_filter(): void
    {
        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')->with(10, 1)->willReturn(null);

        $sut = $this->createSubject($ruleRepository);

        self::assertSame('category_ids:=10', $sut->resolveFilter(10, 1));
    }

    public function test_non_virtual_rule_returns_category_ids_filter(): void
    {
        $rule = $this->createStub(CategoryVirtualRuleInterface::class);
        $rule->method('isVirtual')->willReturn(false);
        $ruleRepository = $this->createStub(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')->willReturn($rule);

        $sut = $this->createSubject($ruleRepository);

        self::assertSame('category_ids:=10', $sut->resolveFilter(10, 1));
    }

    public function test_virtual_category_with_no_children_compiles_own_rule_only(): void
    {
        $this->mockChildIds([]);

        $rule = $this->createMock(CategoryVirtualRuleInterface::class);
        $rule->method('isVirtual')->willReturn(true);
        $rule->method('getCategoryId')->willReturn(10);
        $rule->method('getCompiledFilterCache')->willReturn(null);
        $rule->method('getConditionsSerialized')->willReturn('{"attribute":"color","operator":"==","value":"red"}');
        $rule->method('getVirtualCategoryRootId')->willReturn(null);

        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')->willReturn($rule);
        $this->json->method('unserialize')->willReturn(['attribute' => 'color', 'operator' => '==', 'value' => 'red']);
        $compiler = $this->createStub(ConditionsToFilterByCompiler::class);
        $compiler->method('compile')->willReturn('color:=`red`');

        $rule->expects(self::once())->method('setCompiledFilterCache')->with('color:=`red`');
        $ruleRepository->expects(self::once())->method('save')->with($rule);

        $sut = $this->createSubject($ruleRepository, $compiler);

        self::assertSame('color:=`red`', $sut->resolveFilter(10, 1));
    }

    public function test_virtual_category_returns_cached_filter_without_recompiling(): void
    {
        $rule = $this->createStub(CategoryVirtualRuleInterface::class);
        $rule->method('isVirtual')->willReturn(true);
        $rule->method('getCompiledFilterCache')->willReturn('color:=`red`');

        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')->willReturn($rule);
        $compiler = $this->createMock(ConditionsToFilterByCompiler::class);
        $compiler->expects(self::never())->method('compile');
        $ruleRepository->expects(self::never())->method('save');

        $sut = $this->createSubject($ruleRepository, $compiler);

        self::assertSame('color:=`red`', $sut->resolveFilter(10, 1));
    }

    public function test_virtual_category_merges_direct_child_filters(): void
    {
        $this->mockChildIds([20]);

        $parentRule = $this->createStub(CategoryVirtualRuleInterface::class);
        $parentRule->method('isVirtual')->willReturn(true);
        $parentRule->method('getCategoryId')->willReturn(10);
        $parentRule->method('getCompiledFilterCache')->willReturn(null);
        $parentRule->method('getConditionsSerialized')->willReturn('{}');
        $parentRule->method('getVirtualCategoryRootId')->willReturn(null);

        $ruleRepository = $this->createStub(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')
            ->willReturnMap([
                [10, 1, $parentRule],
                [20, 1, null], // child 20 is a plain static category
            ]);

        $this->json->method('unserialize')->willReturn(['aggregator' => 'all', 'conditions' => []]);
        $compiler = $this->createStub(ConditionsToFilterByCompiler::class);
        $compiler->method('compile')->willReturn(ConditionsToFilterByCompiler::NO_MATCH_FILTER);

        $result = $this->createSubject($ruleRepository, $compiler)->resolveFilter(10, 1);

        self::assertSame(
            '(' . ConditionsToFilterByCompiler::NO_MATCH_FILTER . ') || (category_ids:=20)',
            $result,
        );
    }

    public function test_virtual_category_with_root_merges_root_filter_with_and(): void
    {
        $this->mockChildIds([]);

        $childRule = $this->createStub(CategoryVirtualRuleInterface::class);
        $childRule->method('isVirtual')->willReturn(true);
        $childRule->method('getCategoryId')->willReturn(10);
        $childRule->method('getCompiledFilterCache')->willReturn(null);
        $childRule->method('getConditionsSerialized')->willReturn('{}');
        $childRule->method('getVirtualCategoryRootId')->willReturn(20);

        $ruleRepository = $this->createStub(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')
            ->willReturnMap([
                [10, 1, $childRule],
                [20, 1, null], // root is a plain static category
            ]);

        $this->json->method('unserialize')->willReturn(['aggregator' => 'all', 'conditions' => []]);
        $compiler = $this->createStub(ConditionsToFilterByCompiler::class);
        $compiler->method('compile')->willReturn('color:=`red`');

        self::assertSame(
            '(category_ids:=20) && (color:=`red`)',
            $this->createSubject($ruleRepository, $compiler)->resolveFilter(10, 1),
        );
    }

    public function test_circular_virtual_root_reference_throws_exception(): void
    {
        $this->mockChildIds([]);

        $ruleA = $this->createStub(CategoryVirtualRuleInterface::class);
        $ruleA->method('isVirtual')->willReturn(true);
        $ruleA->method('getCategoryId')->willReturn(10);
        $ruleA->method('getCompiledFilterCache')->willReturn(null);
        $ruleA->method('getConditionsSerialized')->willReturn('{}');
        $ruleA->method('getVirtualCategoryRootId')->willReturn(20);

        $ruleB = $this->createStub(CategoryVirtualRuleInterface::class);
        $ruleB->method('isVirtual')->willReturn(true);
        $ruleB->method('getCategoryId')->willReturn(20);
        $ruleB->method('getCompiledFilterCache')->willReturn(null);
        $ruleB->method('getConditionsSerialized')->willReturn('{}');
        $ruleB->method('getVirtualCategoryRootId')->willReturn(10);

        $ruleRepository = $this->createStub(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')
            ->willReturnMap([
                [10, 1, $ruleA],
                [20, 1, $ruleB],
            ]);

        $this->json->method('unserialize')->willReturn(['aggregator' => 'all', 'conditions' => []]);
        $compiler = $this->createStub(ConditionsToFilterByCompiler::class);
        $compiler->method('compile')->willReturn(ConditionsToFilterByCompiler::NO_MATCH_FILTER);

        $this->expectException(LocalizedException::class);

        $this->createSubject($ruleRepository, $compiler)->resolveFilter(10, 1);
    }

    public function test_root_only_rule_uses_the_mirrored_store_filter(): void
    {
        $rule = $this->createStub(CategoryVirtualRuleInterface::class);
        $rule->method('getCategoryId')->willReturn(7);
        $rule->method('getVirtualCategoryRootId')->willReturn(11);
        $rule->method('isVirtual')->willReturn(true);
        $ruleRepository = $this->createStub(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')->willReturnMap([[7, 3, $rule], [11, 3, null]]);
        $compiler = $this->createStub(ConditionsToFilterByCompiler::class);
        $compiler->method('compile')->willReturn(ConditionsToFilterByCompiler::NO_MATCH_FILTER);
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setStoreId')->with(3);
        $collection->method('getAllIds')->willReturn([]);
        $this->categoryCollectionFactory->method('create')->willReturn($collection);
        $sut = $this->createSubject($ruleRepository, $compiler);

        self::assertSame('category_ids:=11', $sut->resolveFilter(7, 3));
    }
}
