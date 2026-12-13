<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Curation;

use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\Data\QueryMerchandisingInterface;
use RunAsRoot\TypeSense\Api\OverrideManagerInterface;
use RunAsRoot\TypeSense\Api\QueryMerchandisingRepositoryInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Curation\QueryMerchandisingSync;

final class QueryMerchandisingSyncTest extends TestCase
{
    private OverrideManagerInterface&MockObject $overrideManager;
    private CollectionNameResolverInterface&Stub $collectionNameResolver;
    private QueryMerchandisingRepositoryInterface&Stub $repository;
    private bool $enabled = true;
    private QueryMerchandisingSync $sut;

    private function setUpFixture(
        (CollectionNameResolverInterface&Stub)|null $collectionNameResolver = null,
        (QueryMerchandisingRepositoryInterface&Stub)|null $repository = null,
    ): void {
        $this->overrideManager = $this->createMock(OverrideManagerInterface::class);
        $this->collectionNameResolver = $collectionNameResolver
            ?? $this->createStub(CollectionNameResolverInterface::class);
        $this->repository = $repository ?? $this->createStub(QueryMerchandisingRepositoryInterface::class);
        $logger = $this->createStub(LoggerInterface::class);

        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isQueryMerchandiserEnabled')->willReturnCallback(fn() => $this->enabled);
        $this->sut = new QueryMerchandisingSync(
            $this->overrideManager,
            $this->collectionNameResolver,
            $this->repository,
            $logger,
            $config,
        );
    }

    public function test_sync_active_rule_calls_create_override_with_correct_payload(): void
    {
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $repository = $this->createMock(QueryMerchandisingRepositoryInterface::class);
        $this->setUpFixture(collectionNameResolver: $collectionNameResolver, repository: $repository);

        $queryRule = $this->createStub(QueryMerchandisingInterface::class);
        $queryRule->method('isActive')->willReturn(true);
        $queryRule->method('getStoreId')->willReturn(1);
        $queryRule->method('getQuery')->willReturn('red shoes');
        $queryRule->method('getMatchType')->willReturn('exact');
        $queryRule->method('getIncludes')->willReturn([['id' => 101, 'position' => 1]]);
        $queryRule->method('getExcludes')->willReturn([['id' => '202']]);

        $repository->method('getById')->with(5)->willReturn($queryRule);
        $collectionNameResolver->method('resolve')
            ->with('product', 'default', 1)
            ->willReturn('rar_products_default');

        $expectedPayload = [
            'rule' => [
                'query' => 'red shoes',
                'match' => 'exact',
            ],
            'includes' => [['id' => '101', 'position' => 1]],
            'excludes' => [['id' => '202']],
        ];

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with('rar_products_default', 'query_merch_5', $expectedPayload);

        $this->sut->sync(5, 1, 'default');
    }

    public function test_sync_inactive_rule_calls_delete_override(): void
    {
        $repository = $this->createMock(QueryMerchandisingRepositoryInterface::class);
        $this->setUpFixture(repository: $repository);

        $queryRule = $this->createStub(QueryMerchandisingInterface::class);
        $queryRule->method('isActive')->willReturn(false);

        $repository->method('getById')->with(7)->willReturn($queryRule);
        $this->collectionNameResolver->method('resolve')->willReturn('rar_products_german');

        $this->overrideManager->expects(self::never())->method('createOverride');
        $this->overrideManager->expects(self::once())
            ->method('deleteOverride')
            ->with('rar_products_german', 'query_merch_7');

        $this->sut->sync(7, 2, 'german');
    }

    public function test_sync_nonexistent_rule_catches_exception_and_deletes_override(): void
    {
        $repository = $this->createMock(QueryMerchandisingRepositoryInterface::class);
        $this->setUpFixture(repository: $repository);

        $repository->method('getById')->with(99)
            ->willThrowException(new NoSuchEntityException());

        $this->collectionNameResolver->method('resolve')->willReturn('rar_products_default');

        $this->overrideManager->expects(self::never())->method('createOverride');
        $this->overrideManager->expects(self::once())
            ->method('deleteOverride')
            ->with('rar_products_default', 'query_merch_99');

        $this->sut->sync(99, 1, 'default');
    }

    public function test_override_id_format_is_correct(): void
    {
        $repository = $this->createMock(QueryMerchandisingRepositoryInterface::class);
        $this->setUpFixture(repository: $repository);

        $queryRule = $this->createStub(QueryMerchandisingInterface::class);
        $queryRule->method('isActive')->willReturn(true);
        $queryRule->method('getStoreId')->willReturn(3);
        $queryRule->method('getQuery')->willReturn('test');
        $queryRule->method('getMatchType')->willReturn('contains');
        $queryRule->method('getIncludes')->willReturn([]);
        $queryRule->method('getExcludes')->willReturn([]);

        $repository->method('getById')->with(42)->willReturn($queryRule);
        $this->collectionNameResolver->method('resolve')->willReturn('rar_products_en_us');

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with('rar_products_en_us', 'query_merch_42', self::anything());

        $this->sut->sync(42, 3, 'en_us');
    }

    public function test_sync_writes_to_target_collection_instead_of_alias_when_given(): void
    {
        $repository = $this->createMock(QueryMerchandisingRepositoryInterface::class);
        $this->setUpFixture(repository: $repository);

        $queryRule = $this->createStub(QueryMerchandisingInterface::class);
        $queryRule->method('isActive')->willReturn(true);
        $queryRule->method('getStoreId')->willReturn(3);
        $queryRule->method('getQuery')->willReturn('gin');
        $queryRule->method('getMatchType')->willReturn('exact');
        $queryRule->method('getIncludes')->willReturn([]);
        $queryRule->method('getExcludes')->willReturn([]);

        $repository->method('getById')->with(11)->willReturn($queryRule);
        $this->collectionNameResolver->method('resolve')->willReturn('rar_product_de');

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with('rar_product_de_v2', 'query_merch_11', self::anything());

        $this->sut->sync(11, 3, 'de', 'rar_product_de_v2');
    }

    public function test_disabling_merchandising_removes_an_active_override(): void
    {
        $this->setUpFixture();

        $this->enabled = false;
        $rule = $this->createStub(QueryMerchandisingInterface::class);
        $rule->method('isActive')->willReturn(true);
        $rule->method('getStoreId')->willReturn(2);
        $this->repository->method('getById')->willReturn($rule);
        $this->overrideManager->expects(self::never())->method('createOverride');
        $this->overrideManager->expects(self::once())->method('deleteOverride')
            ->with('products', 'query_merch_7', 2);
        $this->sut->sync(7, 2, 'german', 'products');
    }
}
