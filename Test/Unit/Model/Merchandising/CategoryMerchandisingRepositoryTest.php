<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Merchandising;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Api\SearchResultsInterfaceFactory;
use Magento\Framework\Data\Collection\AbstractDb as AbstractCollection;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\Data\CategoryMerchandisingInterface;
use RunAsRoot\TypeSense\Model\Merchandising\CategoryMerchandising;
use RunAsRoot\TypeSense\Model\Merchandising\CategoryMerchandisingFactory;
use RunAsRoot\TypeSense\Model\Merchandising\CategoryMerchandisingRepository;
use RunAsRoot\TypeSense\Model\ResourceModel\CategoryMerchandising as CategoryMerchandisingResource;
use RunAsRoot\TypeSense\Model\ResourceModel\CategoryMerchandising\Collection;
use RunAsRoot\TypeSense\Model\ResourceModel\CategoryMerchandising\CollectionFactory;

final class CategoryMerchandisingRepositoryTest extends TestCase
{
    private CategoryMerchandisingFactory&Stub $factory;
    private CollectionFactory&Stub $collectionFactory;
    private SearchResultsInterfaceFactory&Stub $searchResultsFactory;

    protected function setUp(): void
    {
        $this->factory = $this->createStub(CategoryMerchandisingFactory::class);
        $this->collectionFactory = $this->createStub(CollectionFactory::class);
        $this->searchResultsFactory = $this->createStub(SearchResultsInterfaceFactory::class);
    }

    private function createSubject(
        ?CategoryMerchandisingResource $resource = null,
        ?CollectionProcessorInterface $collectionProcessor = null,
    ): CategoryMerchandisingRepository {
        return new CategoryMerchandisingRepository(
            $this->factory,
            $resource ?? $this->createStub(CategoryMerchandisingResource::class),
            $this->collectionFactory,
            $this->searchResultsFactory,
            $collectionProcessor ?? $this->createStub(CollectionProcessorInterface::class),
        );
    }

    public function test_get_by_id_returns_entity_when_found(): void
    {
        $entity = $this->createStub(CategoryMerchandising::class);
        $entity->method('getId')->willReturn(1);

        $this->factory->method('create')->willReturn($entity);
        $resource = $this->createMock(CategoryMerchandisingResource::class);
        $resource->expects(self::once())
            ->method('load')
            ->with($entity, 1);

        $result = $this->createSubject($resource)->getById(1);

        self::assertSame($entity, $result);
    }

    public function test_get_by_id_throws_when_not_found(): void
    {
        $entity = $this->createStub(CategoryMerchandising::class);
        $entity->method('getId')->willReturn(null);

        $this->factory->method('create')->willReturn($entity);
        $resource = $this->createMock(CategoryMerchandisingResource::class);
        $resource->method('load')->with($entity, 99);

        $this->expectException(NoSuchEntityException::class);

        $this->createSubject($resource)->getById(99);
    }

    public function test_save_persists_entity(): void
    {
        $entity = $this->createStub(CategoryMerchandising::class);

        $resource = $this->createMock(CategoryMerchandisingResource::class);
        $resource->expects(self::once())
            ->method('save')
            ->with($entity);

        $result = $this->createSubject($resource)->save($entity);

        self::assertSame($entity, $result);
    }

    public function test_save_throws_could_not_save_exception_on_error(): void
    {
        $entity = $this->createStub(CategoryMerchandising::class);

        $resource = $this->createStub(CategoryMerchandisingResource::class);
        $resource->method('save')
            ->willThrowException(new \Exception('DB error'));

        $this->expectException(CouldNotSaveException::class);

        $this->createSubject($resource)->save($entity);
    }

    public function test_delete_removes_entity(): void
    {
        $entity = $this->createStub(CategoryMerchandising::class);

        $resource = $this->createMock(CategoryMerchandisingResource::class);
        $resource->expects(self::once())
            ->method('delete')
            ->with($entity);

        $result = $this->createSubject($resource)->delete($entity);

        self::assertTrue($result);
    }

    public function test_delete_throws_could_not_delete_exception_on_error(): void
    {
        $entity = $this->createStub(CategoryMerchandising::class);

        $resource = $this->createStub(CategoryMerchandisingResource::class);
        $resource->method('delete')
            ->willThrowException(new \Exception('DB error'));

        $this->expectException(CouldNotDeleteException::class);

        $this->createSubject($resource)->delete($entity);
    }

    public function test_get_list_returns_search_results(): void
    {
        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(Collection::class);
        $searchResults = $this->createMock(SearchResultsInterface::class);
        $items = [$this->createStub(CategoryMerchandising::class)];

        $this->collectionFactory->method('create')->willReturn($collection);
        $collection->method('getItems')->willReturn($items);
        $collection->method('getSize')->willReturn(1);
        $this->searchResultsFactory->method('create')->willReturn($searchResults);

        $collectionProcessor = $this->createMock(CollectionProcessorInterface::class);
        $collectionProcessor->expects(self::once())
            ->method('process')
            ->with($searchCriteria, $collection);

        $searchResults->expects(self::once())->method('setSearchCriteria')->with($searchCriteria);
        $searchResults->expects(self::once())->method('setItems')->with($items);
        $searchResults->expects(self::once())->method('setTotalCount')->with(1);

        $result = $this->createSubject(collectionProcessor: $collectionProcessor)->getList($searchCriteria);

        self::assertSame($searchResults, $result);
    }
}
