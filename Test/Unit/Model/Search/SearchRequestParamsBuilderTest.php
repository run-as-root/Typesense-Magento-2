<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Search;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Boost\BoostSortBuilder;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Listing\CollectionFieldProvider;
use RunAsRoot\TypeSense\Model\Search\SearchableAttributesProvider;
use RunAsRoot\TypeSense\Model\Search\SearchParametersProvider;
use RunAsRoot\TypeSense\Model\Search\SearchRequestParamsBuilder;

final class SearchRequestParamsBuilderTest extends TestCase
{
    private SearchParametersProvider&Stub $searchParametersProvider;
    private SearchableAttributesProvider&Stub $searchableAttributesProvider;
    private TypeSenseConfigInterface&Stub $config;
    private BoostSortBuilder&Stub $boostSortBuilder;
    private StoreManagerInterface&Stub $storeManager;
    private CollectionNameResolverInterface&Stub $collectionNameResolver;
    private CollectionFieldProvider&Stub $fieldProvider;
    private SearchRequestParamsBuilder $sut;

    private function setUpFixture(
        (SearchParametersProvider&Stub)|null $searchParametersProvider = null,
        (TypeSenseConfigInterface&Stub)|null $config = null,
        (BoostSortBuilder&Stub)|null $boostSortBuilder = null,
        (CollectionNameResolverInterface&Stub)|null $collectionNameResolver = null,
        (CollectionFieldProvider&Stub)|null $fieldProvider = null,
    ): void {
        $this->searchParametersProvider = $searchParametersProvider ?? $this->createStub(SearchParametersProvider::class);
        $this->searchableAttributesProvider = $this->createStub(SearchableAttributesProvider::class);
        $this->searchableAttributesProvider->method('getWeightedFields')
            ->willReturn(['name' => 10, 'sku' => 9, 'description' => 1]);
        $this->config = $config ?? $this->createStub(TypeSenseConfigInterface::class);
        $this->boostSortBuilder = $boostSortBuilder ?? $this->createStub(BoostSortBuilder::class);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->collectionNameResolver = $collectionNameResolver
            ?? $this->createStub(CollectionNameResolverInterface::class);
        $this->fieldProvider = $fieldProvider ?? $this->createStub(CollectionFieldProvider::class);
        $this->sut = new SearchRequestParamsBuilder(
            $this->searchParametersProvider,
            $this->searchableAttributesProvider,
            $this->config,
            $this->boostSortBuilder,
            $this->storeManager,
            $this->collectionNameResolver,
            $this->fieldProvider,
        );
    }

    public function test_build_merges_search_parameters_and_query_by(): void
    {
        $searchParametersProvider = $this->createMock(SearchParametersProvider::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(
            searchParametersProvider: $searchParametersProvider,
            collectionNameResolver: $collectionNameResolver,
        );

        $searchParametersProvider->method('getParameters')
            ->with(4)
            ->willReturn(['text_match_type' => 'max_weight', 'num_typos' => 2, 'prefix' => true]);
        $this->givenCollectionFields(['name'], 4);

        self::assertSame(
            [
                'text_match_type' => 'max_weight',
                'num_typos' => 2,
                'prefix' => true,
                'query_by' => 'name,sku,description',
                'query_by_weights' => '10,9,1',
                'infix' => 'off',
            ],
            $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH, 4),
        );
    }

    public function test_builder_query_by_and_weights_are_aligned(): void
    {
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(collectionNameResolver: $collectionNameResolver);

        $searchableAttributesProvider = $this->createMock(SearchableAttributesProvider::class);
        $searchableAttributesProvider->expects(self::once())->method('getWeightedFields')->with(2)
            ->willReturn(['sku' => 9, 'name' => 5]);
        $this->searchParametersProvider->method('getParameters')->willReturn([]);
        $this->givenCollectionFields(['name']);
        $sut = new SearchRequestParamsBuilder(
            $this->searchParametersProvider,
            $searchableAttributesProvider,
            $this->config,
            $this->boostSortBuilder,
            $this->storeManager,
            $collectionNameResolver,
            $this->fieldProvider,
        );

        self::assertSame(
            ['query_by' => 'sku,name', 'query_by_weights' => '9,5', 'infix' => 'off'],
            $sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2),
        );
    }

    public function test_infix_param_is_aligned_with_query_by(): void
    {
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(collectionNameResolver: $collectionNameResolver);

        $this->searchParametersProvider->method('getParameters')->willReturn([]);
        $this->givenCollectionFields(['name']);
        $this->config->method('isInfixEnabled')->willReturn(true);
        $this->config->method('getInfixFields')->willReturn(['name']);
        $this->config->method('getInfixMode')->willReturn('fallback');

        $params = $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH);

        self::assertSame('fallback,off,off', $params['infix']);
    }

    public function test_infix_param_off_when_disabled(): void
    {
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(collectionNameResolver: $collectionNameResolver);

        $this->searchParametersProvider->method('getParameters')->willReturn([]);
        $this->givenCollectionFields(['name']);
        $this->config->method('isInfixEnabled')->willReturn(false);
        $this->config->method('getInfixFields')->willReturn(['name']);

        $params = $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH);

        self::assertSame('off', $params['infix']);
    }

    public function test_build_returns_same_parameters_for_every_context(): void
    {
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(collectionNameResolver: $collectionNameResolver);

        $this->searchParametersProvider->method('getParameters')->willReturn(['num_typos' => 0]);
        $this->givenCollectionFields(['name']);

        $search = $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH);

        self::assertSame($search, $this->sut->build(SearchRequestParamsBuilder::CONTEXT_AUTOCOMPLETE));
        self::assertSame($search, $this->sut->build(SearchRequestParamsBuilder::CONTEXT_CATEGORY));
    }

    public function test_hybrid_search_adds_embedding_with_vector_query(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenHybridSearch(['name', 'embedding'], 0.25);
        $config->method('isInfixEnabled')->willReturn(true);
        $config->method('getInfixFields')->willReturn(['name']);
        $config->method('getInfixMode')->willReturn('fallback');

        $params = $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2);

        self::assertSame('name,sku,description,embedding', $params['query_by']);
        self::assertSame('10,9,1,0', $params['query_by_weights']);
        self::assertSame('fallback,off,off,off', $params['infix']);
        self::assertSame('embedding:([], alpha: 0.3, distance_threshold: 0.25)', $params['vector_query']);
        self::assertSame('embedding', $params['exclude_fields']);
    }

    public function test_hybrid_vector_query_without_threshold(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenHybridSearch(['name', 'embedding'], null, 1.0);

        $params = $this->sut->build(SearchRequestParamsBuilder::CONTEXT_AUTOCOMPLETE, 2);

        self::assertSame('embedding:([], alpha: 1)', $params['vector_query']);
        self::assertSame('off', $params['infix']);
    }

    public function test_hybrid_search_appends_embedding_to_excluded_fields(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenHybridSearch(['name', 'embedding'], null);
        $this->searchParametersProvider = $this->createStub(SearchParametersProvider::class);
        $this->searchParametersProvider->method('getParameters')->willReturn(['exclude_fields' => 'children']);
        $sut = new SearchRequestParamsBuilder(
            $this->searchParametersProvider,
            $this->searchableAttributesProvider,
            $config,
            $this->boostSortBuilder,
            $this->storeManager,
            $collectionNameResolver,
            $this->fieldProvider,
        );

        self::assertSame('children,embedding', $sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2)['exclude_fields']);
    }

    public function test_category_context_never_uses_hybrid(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenHybridSearch(['name', 'embedding'], 0.25);

        $params = $this->sut->build(SearchRequestParamsBuilder::CONTEXT_CATEGORY, 2);

        self::assertSame('name,sku,description', $params['query_by']);
        self::assertArrayNotHasKey('vector_query', $params);
        self::assertSame('embedding', $params['exclude_fields']);
    }

    public function test_hybrid_off_changes_nothing_without_the_embedding_field(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->searchParametersProvider->method('getParameters')->willReturn([]);
        $config->method('isHybridSearchEnabled')->with(2)->willReturn(false);
        $this->givenCollectionFields(['name', 'price']);

        self::assertSame(
            ['query_by' => 'name,sku,description', 'query_by_weights' => '10,9,1', 'infix' => 'off'],
            $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2),
        );
    }

    public function test_hybrid_off_still_excludes_an_indexed_embedding(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->searchParametersProvider->method('getParameters')->willReturn([]);
        $config->method('isHybridSearchEnabled')->with(2)->willReturn(false);
        $this->givenCollectionFields(['name', 'embedding']);

        self::assertSame(
            [
                'query_by' => 'name,sku,description',
                'query_by_weights' => '10,9,1',
                'infix' => 'off',
                'exclude_fields' => 'embedding',
            ],
            $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2),
        );
    }

    public function test_category_context_excludes_an_indexed_embedding(): void
    {
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(collectionNameResolver: $collectionNameResolver);

        $this->searchParametersProvider->method('getParameters')->willReturn([]);
        $this->givenCollectionFields(['name', 'embedding']);

        $params = $this->sut->build(SearchRequestParamsBuilder::CONTEXT_CATEGORY, 2);

        self::assertSame('embedding', $params['exclude_fields']);
        self::assertArrayNotHasKey('vector_query', $params);
    }

    public function test_category_context_appends_embedding_to_excluded_fields(): void
    {
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(collectionNameResolver: $collectionNameResolver);

        $this->searchParametersProvider->method('getParameters')->willReturn(['exclude_fields' => 'children']);
        $this->givenCollectionFields(['name', 'embedding']);

        self::assertSame(
            'children,embedding',
            $this->sut->build(SearchRequestParamsBuilder::CONTEXT_CATEGORY, 2)['exclude_fields'],
        );
    }

    public function test_category_context_without_the_embedding_field_excludes_nothing(): void
    {
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(collectionNameResolver: $collectionNameResolver);

        $this->searchParametersProvider->method('getParameters')->willReturn([]);
        $this->givenCollectionFields(['name', 'price']);

        self::assertArrayNotHasKey(
            'exclude_fields',
            $this->sut->build(SearchRequestParamsBuilder::CONTEXT_CATEGORY, 2),
        );
    }

    public function test_no_hybrid_without_the_embedding_field_in_the_collection(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenHybridSearch(['name', 'price'], 0.25);

        $params = $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2);

        self::assertSame('name,sku,description', $params['query_by']);
        self::assertArrayNotHasKey('vector_query', $params);
    }

    public function test_relevance_sort_by_is_null_without_boost_rules(): void
    {
        $this->setUpFixture();

        $this->boostSortBuilder->method('buildEvalClause')->willReturn(null);

        self::assertNull($this->sut->getRelevanceSortBy(SearchRequestParamsBuilder::CONTEXT_SEARCH, 1));
    }

    public function test_relevance_sort_uses_configured_buckets(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $boostSortBuilder = $this->createMock(BoostSortBuilder::class);
        $this->setUpFixture(config: $config, boostSortBuilder: $boostSortBuilder);

        $boostSortBuilder->method('buildEvalClause')
            ->with(SearchRequestParamsBuilder::CONTEXT_CATEGORY, 2)
            ->willReturn('_eval([(F1):1000, (F2):-50])');
        $config->method('getBoostTextMatchBuckets')->with(2)->willReturn(7);

        self::assertSame(
            '_text_match(buckets: 7):desc,_eval([(F1):1000, (F2):-50]):desc',
            $this->sut->getRelevanceSortBy(SearchRequestParamsBuilder::CONTEXT_CATEGORY, 2),
        );
    }

    public function test_relevance_sort_resolves_current_store_when_none_given(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $boostSortBuilder = $this->createMock(BoostSortBuilder::class);
        $this->setUpFixture(config: $config, boostSortBuilder: $boostSortBuilder);

        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn('5');
        $this->storeManager->method('getStore')->willReturn($store);
        $boostSortBuilder->expects(self::once())->method('buildEvalClause')
            ->with(SearchRequestParamsBuilder::CONTEXT_SEARCH, 5)
            ->willReturn('_eval([(F1):10])');
        $config->method('getBoostTextMatchBuckets')->with(5)->willReturn(10);

        self::assertSame(
            '_text_match(buckets: 10):desc,_eval([(F1):10]):desc',
            $this->sut->getRelevanceSortBy(SearchRequestParamsBuilder::CONTEXT_SEARCH),
        );
    }

    public function test_relevance_sort_breaks_ties_by_recommended_score(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenTiebreakWithCollectionFields(['name', 'recommended_score']);
        $this->boostSortBuilder->method('buildEvalClause')->willReturn(null);
        $config->method('getBoostTextMatchBuckets')->with(2)->willReturn(10);

        self::assertSame(
            '_text_match(buckets: 10):desc,recommended_score:desc',
            $this->sut->getRelevanceSortBy(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2),
        );
    }

    public function test_boost_clause_comes_before_the_tiebreak(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenTiebreakWithCollectionFields(['name', 'recommended_score']);
        $this->boostSortBuilder->method('buildEvalClause')->willReturn('_eval([(F1):10])');
        $config->method('getBoostTextMatchBuckets')->with(2)->willReturn(10);

        self::assertSame(
            '_text_match(buckets: 10):desc,_eval([(F1):10]):desc,recommended_score:desc',
            $this->sut->getRelevanceSortBy(SearchRequestParamsBuilder::CONTEXT_CATEGORY, 2),
        );
    }

    public function test_no_tiebreak_without_the_field_in_the_collection(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenTiebreakWithCollectionFields(['name', 'price']);
        $this->boostSortBuilder->method('buildEvalClause')->willReturn(null);

        self::assertNull($this->sut->getRelevanceSortBy(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2));
    }

    public function test_disabled_tiebreak_does_not_look_up_the_collection(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $fieldProvider = $this->createMock(CollectionFieldProvider::class);
        $this->setUpFixture(
            config: $config,
            collectionNameResolver: $collectionNameResolver,
            fieldProvider: $fieldProvider,
        );

        $config->method('isRecommendedTiebreakEnabled')->with(2)->willReturn(false);
        $this->boostSortBuilder->method('buildEvalClause')->willReturn(null);
        $collectionNameResolver->expects(self::never())->method('resolve');
        $fieldProvider->expects(self::never())->method('hasField');

        self::assertNull($this->sut->getRelevanceSortBy(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2));
    }

    public function test_hybrid_and_tiebreak_each_check_their_field_in_the_collection(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $collectionNameResolver = $this->createMock(CollectionNameResolverInterface::class);
        $this->setUpFixture(config: $config, collectionNameResolver: $collectionNameResolver);

        $this->givenHybridSearch(['name', 'embedding', 'recommended_score'], null);
        $config->method('isRecommendedTiebreakEnabled')->with(2)->willReturn(true);
        $config->method('getBoostTextMatchBuckets')->willReturn(10);
        $this->boostSortBuilder->method('buildEvalClause')->willReturn(null);

        self::assertSame('name,sku,description,embedding', $this->sut->build(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2)['query_by']);
        self::assertSame(
            '_text_match(buckets: 10):desc,recommended_score:desc',
            $this->sut->getRelevanceSortBy(SearchRequestParamsBuilder::CONTEXT_SEARCH, 2),
        );
    }

    /** @param list<string> $collectionFields */
    private function givenHybridSearch(array $collectionFields, ?float $distanceThreshold, float $alpha = 0.3): void
    {
        $this->givenCollectionFields($collectionFields);
        $this->searchParametersProvider->method('getParameters')->willReturn([]);
        $this->config->method('isHybridSearchEnabled')->with(2)->willReturn(true);
        $this->config->method('getHybridAlpha')->with(2)->willReturn($alpha);
        $this->config->method('getHybridDistanceThreshold')->with(2)->willReturn($distanceThreshold);
    }

    /** @param list<string> $fields */
    private function givenTiebreakWithCollectionFields(array $fields): void
    {
        $this->givenCollectionFields($fields);
        $this->config->method('isRecommendedTiebreakEnabled')->with(2)->willReturn(true);
    }

    /**
     * The product collection of store 2 (the current store when none is given) or the given store has these fields.
     *
     * @param list<string> $fields
     */
    private function givenCollectionFields(array $fields, int $storeId = 2): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn((string) $storeId);
        $store->method('getCode')->willReturn('de');
        $this->storeManager->method('getStore')->willReturn($store);
        $this->collectionNameResolver->method('resolve')->with('product', 'de', $storeId)->willReturn('rar_product_de');
        $this->fieldProvider->method('hasField')->willReturnCallback(
            static fn (string $collection, string $field): bool => $collection === 'rar_product_de'
                && in_array($field, $fields, true),
        );
    }
}
