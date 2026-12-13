<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Boost;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchResultsInterfaceFactory;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Boost\BoostRule;
use RunAsRoot\TypeSense\Model\Boost\BoostRuleFactory;
use RunAsRoot\TypeSense\Model\Boost\BoostRuleRepository;
use RunAsRoot\TypeSense\Model\ResourceModel\BoostRule as BoostRuleResource;
use RunAsRoot\TypeSense\Model\ResourceModel\BoostRule\Collection;
use RunAsRoot\TypeSense\Model\ResourceModel\BoostRule\CollectionFactory;

final class BoostRuleRepositoryTest extends TestCase
{
    private BoostRuleFactory&Stub $factory;
    private CollectionFactory&Stub $collectionFactory;

    protected function setUp(): void
    {
        $this->factory = $this->createStub(BoostRuleFactory::class);
        $this->collectionFactory = $this->createStub(CollectionFactory::class);
    }

    private function createSubject(?BoostRuleResource $resource = null): BoostRuleRepository
    {
        return new BoostRuleRepository(
            $this->factory,
            $resource ?? $this->createStub(BoostRuleResource::class),
            $this->collectionFactory,
            $this->createStub(SearchResultsInterfaceFactory::class),
            $this->createStub(CollectionProcessorInterface::class),
        );
    }

    public function test_get_by_id_returns_entity_when_found(): void
    {
        $entity = $this->createStub(BoostRule::class);
        $entity->method('getId')->willReturn(3);
        $this->factory->method('create')->willReturn($entity);
        $resource = $this->createMock(BoostRuleResource::class);
        $resource->expects(self::once())->method('load')->with($entity, 3);

        self::assertSame($entity, $this->createSubject($resource)->getById(3));
    }

    public function test_get_by_id_throws_when_not_found(): void
    {
        $entity = $this->createStub(BoostRule::class);
        $entity->method('getId')->willReturn(null);
        $this->factory->method('create')->willReturn($entity);

        $this->expectException(NoSuchEntityException::class);

        $this->createSubject()->getById(99);
    }

    public function test_save_wraps_resource_errors(): void
    {
        $entity = $this->createStub(BoostRule::class);
        $resource = $this->createStub(BoostRuleResource::class);
        $resource->method('save')->willThrowException(new \Exception('DB error'));

        $this->expectException(CouldNotSaveException::class);

        $this->createSubject($resource)->save($entity);
    }

    public function test_get_active_for_store_includes_store_zero_and_filters_dates_and_inactive(): void
    {
        $rules = [7 => $this->createStub(BoostRule::class), 2 => $this->createStub(BoostRule::class)];

        $filters = [];
        $orders = [];
        $collection = $this->createStub(Collection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, $condition) use (&$filters, $collection) {
                $filters[$field] = $condition;

                return $collection;
            },
        );
        $collection->method('setOrder')->willReturnCallback(
            function (string $field, string $direction) use (&$orders, $collection) {
                $orders[] = [$field, $direction];

                return $collection;
            },
        );
        $collection->method('getItems')->willReturn($rules);
        $this->collectionFactory->method('create')->willReturn($collection);

        $result = $this->createSubject()->getActiveForStore(3, '2026-11-19');

        self::assertSame(array_values($rules), $result);
        self::assertSame(
            [
                'store_id' => ['in' => [0, 3]],
                'is_active' => ['eq' => 1],
                'from_date' => [['null' => true], ['lteq' => '2026-11-19']],
                'to_date' => [['null' => true], ['gteq' => '2026-11-19']],
            ],
            $filters,
        );
        self::assertSame([['weight', 'DESC'], ['rule_id', 'ASC']], $orders);
    }

    public function test_get_active_for_admin_store_does_not_duplicate_store_zero(): void
    {
        $filters = [];
        $collection = $this->createStub(Collection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, $condition) use (&$filters, $collection) {
                $filters[$field] = $condition;

                return $collection;
            },
        );
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('getItems')->willReturn([]);
        $this->collectionFactory->method('create')->willReturn($collection);

        self::assertSame([], $this->createSubject()->getActiveForStore(0, '2026-11-19'));

        self::assertSame(['in' => [0]], $filters['store_id']);
    }
}
