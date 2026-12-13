<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Curation;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CategoryMerchandisingRepositoryInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\Data\CategoryMerchandisingInterface;
use RunAsRoot\TypeSense\Model\Curation\CategoryMerchandisingSync;
use RunAsRoot\TypeSense\Api\OverrideManagerInterface;
use RunAsRoot\TypeSense\Model\VirtualRule\CategoryListingFilterBuilder;
use RunAsRoot\TypeSense\Model\VirtualRule\CategoryVirtualRuleResolver;

final class CategoryMerchandisingSyncTest extends TestCase
{
    private OverrideManagerInterface&MockObject $overrideManager;
    private SearchCriteriaBuilder&Stub $searchCriteriaBuilder;
    private LoggerInterface&Stub $logger;

    protected function setUp(): void
    {
        $this->overrideManager = $this->createMock(OverrideManagerInterface::class);
        $this->searchCriteriaBuilder = $this->createStub(SearchCriteriaBuilder::class);
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    private function createSubject(
        CollectionNameResolverInterface $collectionNameResolver,
        CategoryMerchandisingRepositoryInterface $repository,
        CategoryVirtualRuleResolver $resolver,
    ): CategoryMerchandisingSync {
        return new CategoryMerchandisingSync(
            $this->overrideManager,
            $collectionNameResolver,
            $repository,
            $this->searchCriteriaBuilder,
            $this->logger,
            new CategoryListingFilterBuilder($resolver),
        );
    }

    public function test_sync_with_pin_and_hide_rules_calls_create_override_with_correct_payload(): void
    {
        $categoryId = 5;
        $storeId = 1;
        $storeCode = 'default';
        $collectionName = 'rar_products_default';

        $pinRule = $this->createStub(CategoryMerchandisingInterface::class);
        $pinRule->method('getAction')->willReturn('pin');
        $pinRule->method('getProductId')->willReturn(101);
        $pinRule->method('getPosition')->willReturn(1);

        $hideRule = $this->createStub(CategoryMerchandisingInterface::class);
        $hideRule->method('getAction')->willReturn('hide');
        $hideRule->method('getProductId')->willReturn(202);
        $hideRule->method('getPosition')->willReturn(0);

        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([$pinRule, $hideRule]);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $repository = $this->createMock(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->with($searchCriteria)->willReturn($searchResults);

        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $collectionNameResolver->method('resolve')
            ->with('product', $storeCode, $storeId)
            ->willReturn($collectionName);

        $expectedPayload = [
            'rule' => [
                'query' => '*',
                'match' => 'exact',
                'filter_by' => "(category_ids:={$categoryId}) && visibility:[2,4]",
            ],
            'includes' => [
                ['id' => '101', 'position' => 1],
            ],
            'excludes' => [
                ['id' => '202'],
            ],
        ];

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with($collectionName, 'cat_merch_5_1', $expectedPayload);

        $resolver = $this->createMock(CategoryVirtualRuleResolver::class);
        $resolver->method('resolveFilter')->with($categoryId, $storeId)->willReturn("category_ids:={$categoryId}");

        $sut = $this->createSubject($collectionNameResolver, $repository, $resolver);
        $sut->sync($categoryId, $storeId, $storeCode);
    }

    public function test_sync_with_no_rules_calls_delete_override(): void
    {
        $categoryId = 3;
        $storeId = 2;
        $storeCode = 'german';
        $collectionName = 'rar_products_german';

        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([]);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $repository = $this->createMock(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->with($searchCriteria)->willReturn($searchResults);

        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $collectionNameResolver->method('resolve')
            ->with('product', $storeCode, $storeId)
            ->willReturn($collectionName);

        $this->overrideManager->expects(self::never())->method('createOverride');
        $this->overrideManager->expects(self::once())
            ->method('deleteOverride')
            ->with($collectionName, 'cat_merch_3_2');

        $resolver = $this->createMock(CategoryVirtualRuleResolver::class);
        $resolver->method('resolveFilter')->with($categoryId, $storeId)->willReturn("category_ids:={$categoryId}");

        $sut = $this->createSubject($collectionNameResolver, $repository, $resolver);
        $sut->sync($categoryId, $storeId, $storeCode);
    }

    public function test_override_id_format_is_correct(): void
    {
        $categoryId = 42;
        $storeId = 7;
        $storeCode = 'en_us';
        $collectionName = 'rar_products_en_us';

        $pinRule = $this->createStub(CategoryMerchandisingInterface::class);
        $pinRule->method('getAction')->willReturn('pin');
        $pinRule->method('getProductId')->willReturn(10);
        $pinRule->method('getPosition')->willReturn(2);

        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([$pinRule]);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $repository = $this->createStub(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->willReturn($searchResults);
        $collectionNameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $collectionNameResolver->method('resolve')->willReturn($collectionName);

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with($collectionName, 'cat_merch_42_7', self::anything());

        $resolver = $this->createMock(CategoryVirtualRuleResolver::class);
        $resolver->method('resolveFilter')->with($categoryId, $storeId)->willReturn("category_ids:={$categoryId}");

        $sut = $this->createSubject($collectionNameResolver, $repository, $resolver);
        $sut->sync($categoryId, $storeId, $storeCode);
    }

    public function test_collection_name_is_resolved_via_collection_name_resolver(): void
    {
        $categoryId = 1;
        $storeId = 3;
        $storeCode = 'french';
        $resolvedCollection = 'rar_products_french';

        $pinRule = $this->createStub(CategoryMerchandisingInterface::class);
        $pinRule->method('getAction')->willReturn('pin');
        $pinRule->method('getProductId')->willReturn(55);
        $pinRule->method('getPosition')->willReturn(1);

        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([$pinRule]);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $repository = $this->createStub(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->willReturn($searchResults);

        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $collectionNameResolver->expects(self::once())
            ->method('resolve')
            ->with('product', $storeCode, $storeId)
            ->willReturn($resolvedCollection);

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with($resolvedCollection, self::anything(), self::anything());

        $resolver = $this->createMock(CategoryVirtualRuleResolver::class);
        $resolver->method('resolveFilter')->with($categoryId, $storeId)->willReturn("category_ids:={$categoryId}");

        $sut = $this->createSubject($collectionNameResolver, $repository, $resolver);
        $sut->sync($categoryId, $storeId, $storeCode);
    }

    public function test_sync_with_only_pin_rules_produces_empty_excludes(): void
    {
        $categoryId = 10;
        $storeId = 1;
        $storeCode = 'default';
        $collectionName = 'rar_products_default';

        $pinRule1 = $this->createStub(CategoryMerchandisingInterface::class);
        $pinRule1->method('getAction')->willReturn('pin');
        $pinRule1->method('getProductId')->willReturn(11);
        $pinRule1->method('getPosition')->willReturn(1);

        $pinRule2 = $this->createStub(CategoryMerchandisingInterface::class);
        $pinRule2->method('getAction')->willReturn('pin');
        $pinRule2->method('getProductId')->willReturn(22);
        $pinRule2->method('getPosition')->willReturn(2);

        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([$pinRule1, $pinRule2]);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $repository = $this->createStub(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->willReturn($searchResults);
        $collectionNameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $collectionNameResolver->method('resolve')->willReturn($collectionName);

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with(
                $collectionName,
                'cat_merch_10_1',
                self::callback(function (array $payload): bool {
                    return $payload['includes'] === [
                        ['id' => '11', 'position' => 1],
                        ['id' => '22', 'position' => 2],
                    ] && $payload['excludes'] === [];
                }),
            );

        $resolver = $this->createMock(CategoryVirtualRuleResolver::class);
        $resolver->method('resolveFilter')->with($categoryId, $storeId)->willReturn("category_ids:={$categoryId}");

        $sut = $this->createSubject($collectionNameResolver, $repository, $resolver);
        $sut->sync($categoryId, $storeId, $storeCode);
    }

    public function test_sync_uses_resolver_output_as_filter_by_for_virtual_categories(): void
    {
        $categoryId = 8;
        $storeId = 1;
        $storeCode = 'default';
        $collectionName = 'rar_products_default';

        $pinRule = $this->createStub(CategoryMerchandisingInterface::class);
        $pinRule->method('getAction')->willReturn('pin');
        $pinRule->method('getProductId')->willReturn(1);
        $pinRule->method('getPosition')->willReturn(1);

        $searchCriteria = $this->createStub(SearchCriteriaInterface::class);
        $searchResults = $this->createStub(SearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([$pinRule]);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);
        $repository = $this->createStub(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->willReturn($searchResults);
        $collectionNameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $collectionNameResolver->method('resolve')->willReturn($collectionName);

        $resolver = $this->createMock(CategoryVirtualRuleResolver::class);
        $resolver->method('resolveFilter')
            ->with($categoryId, $storeId)
            ->willReturn('color:=`red` || category_ids:=9');

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with(
                $collectionName,
                'cat_merch_8_1',
                self::callback(fn(array $payload): bool =>
                    $payload['rule']['filter_by'] === '(color:=`red` || category_ids:=9) && visibility:[2,4]'),
            );

        $sut = $this->createSubject($collectionNameResolver, $repository, $resolver);
        $sut->sync($categoryId, $storeId, $storeCode);
    }

    public function test_sync_writes_to_target_collection_instead_of_alias_when_given(): void
    {
        $pinRule = $this->createStub(CategoryMerchandisingInterface::class);
        $pinRule->method('getAction')->willReturn('pin');
        $pinRule->method('getProductId')->willReturn(1);
        $pinRule->method('getPosition')->willReturn(1);

        $searchResults = $this->createStub(SearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([$pinRule]);
        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($this->createStub(SearchCriteriaInterface::class));
        $repository = $this->createStub(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->willReturn($searchResults);
        $collectionNameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $collectionNameResolver->method('resolve')->willReturn('rar_product_de');
        $resolver = $this->createStub(CategoryVirtualRuleResolver::class);
        $resolver->method('resolveFilter')->willReturn('category_ids:=5');

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with('rar_product_de_v2', 'cat_merch_5_3', self::anything());

        $sut = $this->createSubject($collectionNameResolver, $repository, $resolver);
        $sut->sync(5, 3, 'de', 'rar_product_de_v2');
    }

    public function test_sync_rule_filter_by_equals_storefront_listing_filter(): void
    {
        $pinRule = $this->createStub(CategoryMerchandisingInterface::class);
        $pinRule->method('getAction')->willReturn('pin');
        $pinRule->method('getProductId')->willReturn(1);
        $pinRule->method('getPosition')->willReturn(1);

        $searchResults = $this->createStub(SearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn([$pinRule]);
        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($this->createStub(SearchCriteriaInterface::class));
        $repository = $this->createStub(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->willReturn($searchResults);
        $collectionNameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $collectionNameResolver->method('resolve')->willReturn('rar_product_de');
        $resolver = $this->createMock(CategoryVirtualRuleResolver::class);
        $resolver->method('resolveFilter')->with(5, 3)->willReturn('category_ids:=5');

        $expected = (new CategoryListingFilterBuilder($resolver))->build(5, 3);

        $this->overrideManager->expects(self::once())
            ->method('createOverride')
            ->with(
                'rar_product_de',
                'cat_merch_5_3',
                self::callback(fn(array $payload): bool => $payload['rule']['filter_by'] === $expected),
            );

        $sut = $this->createSubject($collectionNameResolver, $repository, $resolver);
        $sut->sync(5, 3, 'de');
    }
}
