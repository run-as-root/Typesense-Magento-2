<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\VirtualRule;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Api\SearchResultsInterfaceFactory;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\Data\CategoryVirtualRuleInterface;
use RunAsRoot\TypeSense\Model\ResourceModel\CategoryVirtualRule as CategoryVirtualRuleResource;
use RunAsRoot\TypeSense\Model\ResourceModel\CategoryVirtualRule\Collection;
use RunAsRoot\TypeSense\Model\ResourceModel\CategoryVirtualRule\CollectionFactory;
use RunAsRoot\TypeSense\Model\VirtualRule\CategoryVirtualRule;
use RunAsRoot\TypeSense\Model\VirtualRule\CategoryVirtualRuleFactory;
use RunAsRoot\TypeSense\Model\VirtualRule\CategoryVirtualRuleRepository;

final class CategoryVirtualRuleRepositoryTest extends TestCase
{
    private CategoryVirtualRuleFactory&Stub $factory;
    private CollectionFactory&Stub $collectionFactory;
    private SearchResultsInterfaceFactory&Stub $searchResultsFactory;
    private SearchCriteriaBuilder&Stub $searchCriteriaBuilder;

    protected function setUp(): void
    {
        $this->factory = $this->createStub(CategoryVirtualRuleFactory::class);
        $this->collectionFactory = $this->createStub(CollectionFactory::class);
        $this->searchResultsFactory = $this->createStub(SearchResultsInterfaceFactory::class);
        $this->searchCriteriaBuilder = $this->createStub(SearchCriteriaBuilder::class);
    }

    private function createSubject(
        ?CategoryVirtualRuleResource $resource = null,
        ?CollectionProcessorInterface $collectionProcessor = null,
    ): CategoryVirtualRuleRepository {
        return new CategoryVirtualRuleRepository(
            $this->factory,
            $resource ?? $this->createStub(CategoryVirtualRuleResource::class),
            $this->collectionFactory,
            $this->searchResultsFactory,
            $collectionProcessor ?? $this->createStub(CollectionProcessorInterface::class),
            $this->searchCriteriaBuilder,
        );
    }

    public function test_get_by_id_returns_entity_when_found(): void
    {
        $entity = $this->createStub(CategoryVirtualRule::class);
        $entity->method('getId')->willReturn(1);

        $this->factory->method('create')->willReturn($entity);
        $resource = $this->createMock(CategoryVirtualRuleResource::class);
        $resource->expects(self::once())->method('load')->with($entity, 1);

        self::assertSame($entity, $this->createSubject($resource)->getById(1));
    }

    public function test_get_by_id_throws_when_not_found(): void
    {
        $entity = $this->createStub(CategoryVirtualRule::class);
        $entity->method('getId')->willReturn(null);

        $this->factory->method('create')->willReturn($entity);
        $resource = $this->createMock(CategoryVirtualRuleResource::class);
        $resource->method('load')->with($entity, 99);

        $this->expectException(NoSuchEntityException::class);

        $this->createSubject($resource)->getById(99);
    }

    public function test_save_persists_entity(): void
    {
        $entity = $this->createStub(CategoryVirtualRule::class);

        $resource = $this->createMock(CategoryVirtualRuleResource::class);
        $resource->expects(self::once())->method('save')->with($entity);

        self::assertSame($entity, $this->createSubject($resource)->save($entity));
    }

    public function test_save_throws_could_not_save_exception_on_error(): void
    {
        $entity = $this->createStub(CategoryVirtualRule::class);

        $resource = $this->createStub(CategoryVirtualRuleResource::class);
        $resource->method('save')->willThrowException(new \Exception('DB error'));

        $this->expectException(CouldNotSaveException::class);

        $this->createSubject($resource)->save($entity);
    }

    public function test_delete_removes_entity(): void
    {
        $entity = $this->createStub(CategoryVirtualRule::class);

        $resource = $this->createMock(CategoryVirtualRuleResource::class);
        $resource->expects(self::once())->method('delete')->with($entity);

        self::assertTrue($this->createSubject($resource)->delete($entity));
    }

    public function test_delete_throws_could_not_delete_exception_on_error(): void
    {
        $entity = $this->createStub(CategoryVirtualRule::class);

        $resource = $this->createStub(CategoryVirtualRuleResource::class);
        $resource->method('delete')->willThrowException(new \Exception('DB error'));

        $this->expectException(CouldNotDeleteException::class);

        $this->createSubject($resource)->delete($entity);
    }

    public function test_get_list_returns_search_results(): void
    {
        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(Collection::class);
        $searchResults = $this->createMock(SearchResultsInterface::class);
        $items = [$this->createStub(CategoryVirtualRule::class)];

        $this->collectionFactory->method('create')->willReturn($collection);
        $collection->method('getItems')->willReturn($items);
        $collection->method('getSize')->willReturn(1);
        $this->searchResultsFactory->method('create')->willReturn($searchResults);

        $collectionProcessor = $this->createMock(CollectionProcessorInterface::class);
        $collectionProcessor->expects(self::once())->method('process')->with($searchCriteria, $collection);
        $searchResults->expects(self::once())->method('setSearchCriteria')->with($searchCriteria);
        $searchResults->expects(self::once())->method('setItems')->with($items);
        $searchResults->expects(self::once())->method('setTotalCount')->with(1);

        $sut = $this->createSubject(collectionProcessor: $collectionProcessor);

        self::assertSame($searchResults, $sut->getList($searchCriteria));
    }

    public function test_find_by_category_and_store_returns_first_match(): void
    {
        $rule = $this->createStub(CategoryVirtualRuleInterface::class);
        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(Collection::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $this->collectionFactory->method('create')->willReturn($collection);
        $collection->method('getItems')->willReturn([$rule]);
        $collection->method('getSize')->willReturn(1);
        $this->searchResultsFactory->method('create')->willReturn($searchResults);
        $searchResults->method('getItems')->willReturn([$rule]);

        self::assertSame($rule, $this->createSubject()->findByCategoryAndStore(10, 1));
    }

    public function test_find_by_category_and_store_returns_null_when_no_match(): void
    {
        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(Collection::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $this->collectionFactory->method('create')->willReturn($collection);
        $collection->method('getItems')->willReturn([]);
        $collection->method('getSize')->willReturn(0);
        $this->searchResultsFactory->method('create')->willReturn($searchResults);
        $searchResults->method('getItems')->willReturn([]);

        self::assertNull($this->createSubject()->findByCategoryAndStore(10, 1));
    }

    public function test_find_rules_by_virtual_category_root_id_returns_mirrors(): void
    {
        $mirrorRule = $this->createStub(CategoryVirtualRuleInterface::class);
        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(Collection::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $this->collectionFactory->method('create')->willReturn($collection);
        $collection->method('getItems')->willReturn([$mirrorRule]);
        $collection->method('getSize')->willReturn(1);
        $this->searchResultsFactory->method('create')->willReturn($searchResults);
        $searchResults->method('getItems')->willReturn([$mirrorRule]);

        self::assertSame([$mirrorRule], $this->createSubject()->findRulesByVirtualCategoryRootId(30, 1));
    }

    public function test_find_rules_by_virtual_category_root_id_returns_empty_array_when_no_mirrors(): void
    {
        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(Collection::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $this->collectionFactory->method('create')->willReturn($collection);
        $collection->method('getItems')->willReturn([]);
        $collection->method('getSize')->willReturn(0);
        $this->searchResultsFactory->method('create')->willReturn($searchResults);
        $searchResults->method('getItems')->willReturn([]);

        self::assertSame([], $this->createSubject()->findRulesByVirtualCategoryRootId(30, 1));
    }
}
