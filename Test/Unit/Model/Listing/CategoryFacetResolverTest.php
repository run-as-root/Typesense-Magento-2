<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Listing;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Listing\CategoryFacetResolver;

final class CategoryFacetResolverTest extends TestCase
{
    private CategoryRepositoryInterface&Stub $categoryRepository;
    private Collection&Stub $children;
    private CategoryFacetResolver $sut;

    private function setUpFixture(
        (CategoryRepositoryInterface&Stub)|null $categoryRepository = null,
        (Collection&Stub)|null $children = null,
        (CollectionFactory&Stub)|null $collectionFactory = null,
    ): void {
        $this->categoryRepository = $categoryRepository ?? $this->createStub(CategoryRepositoryInterface::class);
        $this->children = $children ?? $this->createStub(Collection::class);
        $allCategories = $this->createStub(Collection::class);
        $allCategories->method('getSize')->willReturn(350);
        $collectionFactory ??= $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnOnConsecutiveCalls($this->children, $allCategories);
        $this->sut = new CategoryFacetResolver($this->categoryRepository, $collectionFactory);
    }

    public function test_category_facet_lists_the_active_children_with_store_names_in_position_order(): void
    {
        $children = $this->createMock(Collection::class);
        $this->setUpFixture(children: $children);

        $children->expects(self::once())->method('setStoreId')->with(3)->willReturnSelf();
        $children->expects(self::once())->method('addAttributeToSelect')->with('name')->willReturnSelf();
        $children->expects(self::once())->method('addAttributeToFilter')->with('is_active', ['eq' => 1])->willReturnSelf();
        $children->expects(self::once())->method('addFieldToFilter')->with('parent_id', ['eq' => 15])->willReturnSelf();
        $children->expects(self::once())->method('setOrder')->with('position', 'ASC')->willReturnSelf();
        $this->givenChildren([[22, 'Kräuterlikör'], [7, 'Kräuter-Schnaps & Likör']]);

        self::assertSame([
            'field' => 'category_ids',
            'param' => 'cat',
            'label' => 'Category',
            'type' => 'category',
            'searchable' => false,
            'boolean' => false,
            'numeric' => 'int32',
            'values' => [
                ['value' => '22', 'label' => 'Kräuterlikör'],
                ['value' => '7', 'label' => 'Kräuter-Schnaps & Likör'],
            ],
            // Every category id can be on the products, so no child can fall outside the facet values.
            'maxValues' => 350,
        ], $this->sut->resolve($this->category(15, true), 3));
    }

    public function test_no_category_facet_without_active_children(): void
    {
        $children = $this->createMock(Collection::class);
        $this->setUpFixture(children: $children);

        $this->givenFluentChildren($children, 7);
        $this->givenChildren([]);

        self::assertNull($this->sut->resolve($this->category(7, true), 3));
    }

    public function test_no_category_facet_below_an_inactive_category(): void
    {
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $this->setUpFixture(collectionFactory: $collectionFactory);

        $collectionFactory->expects(self::never())->method('create');

        self::assertNull($this->sut->resolve($this->category(15, false), 3));
    }

    public function test_search_facet_lists_the_top_level_categories_below_the_store_root(): void
    {
        $categoryRepository = $this->createMock(CategoryRepositoryInterface::class);
        $children = $this->createMock(Collection::class);
        $this->setUpFixture(categoryRepository: $categoryRepository, children: $children);

        $categoryRepository->method('get')->with(2, 3)->willReturn($this->category(2, true));
        $this->givenFluentChildren($children, 2);
        $this->givenChildren([[15, 'Kräuter, Rum & Punsch']]);

        $facet = $this->sut->resolveForStoreRoot(2, 3);

        self::assertSame([['value' => '15', 'label' => 'Kräuter, Rum & Punsch']], $facet['values'] ?? null);
    }

    public function test_no_search_facet_when_the_store_root_is_missing(): void
    {
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $this->setUpFixture(collectionFactory: $collectionFactory);

        $this->categoryRepository->method('get')->willThrowException(new NoSuchEntityException());
        $collectionFactory->expects(self::never())->method('create');

        self::assertNull($this->sut->resolveForStoreRoot(99, 3));
    }

    private function givenFluentChildren(Collection&MockObject $children, int $parentId): void
    {
        $children->method('setStoreId')->willReturnSelf();
        $children->method('addAttributeToSelect')->willReturnSelf();
        $children->method('addAttributeToFilter')->willReturnSelf();
        $children->expects(self::once())->method('addFieldToFilter')->with('parent_id', ['eq' => $parentId])->willReturnSelf();
        $children->method('setOrder')->willReturnSelf();
    }

    /** @param list<array{int, string}> $rows */
    private function givenChildren(array $rows): void
    {
        $children = [];
        foreach ($rows as [$id, $name]) {
            $child = $this->createStub(Category::class);
            $child->method('getId')->willReturn((string) $id);
            $child->method('getName')->willReturn($name);
            $children[] = $child;
        }
        $this->children->method('getIterator')->willReturn(new \ArrayIterator($children));
    }

    private function category(int $id, bool $isActive): Category&Stub
    {
        $category = $this->createStub(Category::class);
        $category->method('getId')->willReturn((string) $id);
        $category->method('getIsActive')->willReturn($isActive);

        return $category;
    }
}
