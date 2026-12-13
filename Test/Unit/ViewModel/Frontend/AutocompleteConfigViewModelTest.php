<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\ViewModel\Frontend;

use Magento\Search\Helper\Data as SearchHelper;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductSchemaProviderInterface;
use RunAsRoot\TypeSense\Model\Search\SearchParametersProvider;
use RunAsRoot\TypeSense\Model\Search\SearchRequestParamsBuilder;
use RunAsRoot\TypeSense\ViewModel\Frontend\AutocompleteConfigViewModel;

final class AutocompleteConfigViewModelTest extends TestCase
{
    private StoreManagerInterface&Stub $storeManager;
    private CollectionNameResolverInterface&Stub $collectionNameResolver;
    private SearchHelper&Stub $searchHelper;
    private ProductSchemaProviderInterface&Stub $schemaProvider;

    protected function setUp(): void
    {
        $this->storeManager          = $this->createStub(StoreManagerInterface::class);
        $this->collectionNameResolver = $this->createStub(CollectionNameResolverInterface::class);

        $store = $this->createStub(Store::class);
        $store->method('getCode')->willReturn('default');
        $store->method('getId')->willReturn(1);
        $store->method('getBaseUrl')->willReturn('https://shop.test/de/');
        $this->storeManager->method('getStore')->willReturn($store);

        $this->searchHelper = $this->createStub(SearchHelper::class);
        $this->schemaProvider = $this->createStub(ProductSchemaProviderInterface::class);
    }

    private function createSubject(
        ?TypeSenseConfigInterface $config = null,
        ?SearchRequestParamsBuilder $requestParamsBuilder = null,
        ?SearchParametersProvider $searchParametersProvider = null,
    ): AutocompleteConfigViewModel {
        return new AutocompleteConfigViewModel(
            $config ?? $this->createStub(TypeSenseConfigInterface::class),
            $this->storeManager,
            $this->collectionNameResolver,
            $requestParamsBuilder ?? $this->createStub(SearchRequestParamsBuilder::class),
            $searchParametersProvider ?? $this->createStub(SearchParametersProvider::class),
            $this->searchHelper,
            $this->schemaProvider,
        );
    }

    public function test_is_enabled_returns_true_when_both_module_and_autocomplete_are_enabled(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('isAutocompleteEnabled')->willReturn(true);

        self::assertTrue($this->createSubject($config)->isEnabled());
    }

    public function test_is_enabled_returns_false_when_module_is_disabled(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isEnabled')->willReturn(false);
        $config->method('isAutocompleteEnabled')->willReturn(true);

        self::assertFalse($this->createSubject($config)->isEnabled());
    }

    public function test_is_enabled_returns_false_when_autocomplete_is_disabled(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('isAutocompleteEnabled')->willReturn(false);

        self::assertFalse($this->createSubject($config)->isEnabled());
    }

    public function test_autocomplete_config_has_min_query_length_collections_and_no_admin_key(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getApiKey')->willReturn('admin-secret-key');
        $config->method('getSearchOnlyApiKey')->willReturn('search-only-key');
        $config->method('getAutocompleteProductCount')->willReturn(6);
        $config->method('getAutocompleteCategoryCount')->willReturn(3);
        $config->method('getAutocompleteCmsPageCount')->willReturn(2);
        $config->method('getAutocompleteSuggestionCount')->willReturn(4);
        $config->method('isCategoryIndexingEnabled')->willReturn(true);
        $config->method('isCmsPageIndexingEnabled')->willReturn(true);
        $config->method('isSuggestionIndexingEnabled')->willReturn(true);
        $this->searchHelper->method('getMinQueryLength')->willReturn('3');
        $this->searchHelper->method('getResultUrl')->willReturn('https://shop.test/de/catalogsearch/result/');
        $this->collectionNameResolver
            ->method('resolve')
            ->willReturnMap([
                ['product', 'default', 1, 'prefix_product_default'],
                ['category', 'default', 1, 'prefix_category_default'],
                ['cms_page', 'default', 1, 'prefix_cms_page_default'],
                ['suggestion', 'default', 1, 'prefix_suggestion_default'],
            ]);

        $sut = $this->createSubject($config);
        $result = $sut->getConfig();

        self::assertSame(3, $result['minQueryLength']);
        self::assertSame('prefix_product_default', $result['productCollection']);
        self::assertSame('prefix_category_default', $result['categoryCollection']);
        self::assertSame('prefix_cms_page_default', $result['pageCollection']);
        self::assertSame('prefix_suggestion_default', $result['suggestionCollection']);
        self::assertSame(6, $result['productCount']);
        self::assertSame(3, $result['categoryCount']);
        self::assertSame(2, $result['pageCount']);
        self::assertSame(4, $result['suggestionCount']);
        self::assertSame('https://shop.test/de/catalogsearch/result/', $result['searchUrl']);
        self::assertSame('https://shop.test/de/', $result['baseUrl']);

        // The shared client (js/client-loader.phtml) holds the search-only key; this config needs none.
        $json = $sut->getJsonConfig();
        self::assertStringNotContainsString('admin-secret-key', $json);
        self::assertStringNotContainsString('search-only-key', $json);
        self::assertStringNotContainsStringIgnoringCase('apikey', $json);
    }

    public function test_sections_without_an_index_or_a_count_have_no_collection(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAutocompleteCategoryCount')->willReturn(0);
        $config->method('getAutocompleteCmsPageCount')->willReturn(2);
        $config->method('getAutocompleteSuggestionCount')->willReturn(4);
        $config->method('isCategoryIndexingEnabled')->willReturn(true);
        $config->method('isCmsPageIndexingEnabled')->willReturn(false);
        $config->method('isSuggestionIndexingEnabled')->willReturn(true);
        $this->collectionNameResolver->method('resolve')->willReturn('collection');

        $result = $this->createSubject($config)->getConfig();

        self::assertNull($result['categoryCollection']);
        self::assertNull($result['pageCollection']);
        self::assertSame('collection', $result['suggestionCollection']);
    }

    public function test_group_by_is_used_only_for_a_faceted_schema_field(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $this->schemaProvider->method('getFields')->willReturn([
            ['name' => 'variant_group', 'type' => 'string', 'facet' => true],
            ['name' => 'name', 'type' => 'string'],
        ]);
        $groupBy = 'variant_group';
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAutocompleteGroupBy')->willReturnCallback(
            static function () use (&$groupBy): string {
                return $groupBy;
            },
        );

        $sut = $this->createSubject($config);

        self::assertSame('variant_group', $sut->getConfig()['groupBy']);

        $groupBy = 'name';
        self::assertNull($sut->getConfig()['groupBy']);

        $groupBy = 'missing_field';
        self::assertNull($sut->getConfig()['groupBy']);

        $groupBy = '';
        self::assertNull($sut->getConfig()['groupBy']);
    }

    public function test_config_carries_highlighting_and_price_visibility(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('isHighlightEnabled')->with(1)->willReturn(true);

        $result = $this->createSubject($config)->getConfig();

        self::assertTrue($result['highlight']);
        self::assertTrue($result['showPrices']);
    }

    public function test_config_carries_the_product_fields_the_dropdown_reads(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');

        self::assertSame(
            ['id', 'name', 'sku', 'url', 'image_url', 'final_price', 'price'],
            $this->createSubject()->getConfig()['productFields'],
        );
    }

    public function test_extra_product_fields_are_appended_without_duplicates(): void
    {
        $searchParametersProvider = $this->createStub(SearchParametersProvider::class);
        $requestParamsBuilder = $this->createStub(SearchRequestParamsBuilder::class);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $sut = new AutocompleteConfigViewModel(
            $config,
            $this->storeManager,
            $this->collectionNameResolver,
            $requestParamsBuilder,
            $searchParametersProvider,
            $this->searchHelper,
            $this->schemaProvider,
            ['uvp_price', 'sku', 'uvp_price'],
        );

        $expected = ['id', 'name', 'sku', 'url', 'image_url', 'final_price', 'price', 'uvp_price'];
        self::assertSame($expected, $sut->getProductFields());
        self::assertSame($expected, $sut->getConfig()['productFields']);
    }

    public function test_product_fields_follow_get_product_fields(): void
    {
        $searchParametersProvider = $this->createStub(SearchParametersProvider::class);
        $requestParamsBuilder = $this->createStub(SearchRequestParamsBuilder::class);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $sut = $this->getMockBuilder(AutocompleteConfigViewModel::class)
            ->setConstructorArgs([
                $config,
                $this->storeManager,
                $this->collectionNameResolver,
                $requestParamsBuilder,
                $searchParametersProvider,
                $this->searchHelper,
                $this->schemaProvider,
            ])
            ->onlyMethods(['getProductFields'])
            ->getMock();
        $sut->expects(self::once())->method('getProductFields')->willReturn(['id', 'name', 'brand']);

        self::assertSame(['id', 'name', 'brand'], $sut->getConfig()['productFields']);
    }

    public function test_search_form_values_come_from_magento_search_settings(): void
    {
        $this->searchHelper->method('getMinQueryLength')->willReturn('2');
        $this->searchHelper->method('getMaxQueryLength')->willReturn('128');
        $this->searchHelper->method('getResultUrl')->willReturn('https://shop.test/catalogsearch/result/');
        $this->searchHelper->method('getQueryParamName')->willReturn('q');
        $this->searchHelper->method('getEscapedQueryText')->willReturn('&lt;b&gt;');

        $sut = $this->createSubject();
        self::assertSame(2, $sut->getMinQueryLength());
        self::assertSame(128, $sut->getMaxQueryLength());
        self::assertSame('https://shop.test/catalogsearch/result/', $sut->getResultUrl());
        self::assertSame('q', $sut->getQueryParamName());
        self::assertSame('&lt;b&gt;', $sut->getEscapedQueryText());
    }

    public function test_get_json_config_returns_valid_json_string(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAutocompleteProductCount')->willReturn(4);

        $this->collectionNameResolver->method('resolve')->willReturn('collection_name');

        $json = $this->createSubject($config)->getJsonConfig();

        self::assertJson($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame(4, $decoded['productCount']);
    }

    public function test_config_contains_request_and_cache_params(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $requestParamsBuilder = $this->createMock(SearchRequestParamsBuilder::class);
        $requestParamsBuilder->method('build')
            ->with(SearchRequestParamsBuilder::CONTEXT_AUTOCOMPLETE, 1)
            ->willReturn(['query_by' => 'name,sku,description', 'num_typos' => 2]);
        $requestParamsBuilder->method('getRelevanceSortBy')
            ->with(SearchRequestParamsBuilder::CONTEXT_AUTOCOMPLETE, 1)
            ->willReturn(null);
        $searchParametersProvider = $this->createMock(SearchParametersProvider::class);
        $searchParametersProvider->method('getCacheParameters')
            ->with(1)
            ->willReturn(['use_cache' => true, 'cache_ttl' => 300]);

        $sut = $this->createSubject(
            requestParamsBuilder: $requestParamsBuilder,
            searchParametersProvider: $searchParametersProvider,
        );
        $result = $sut->getConfig();

        self::assertSame(['query_by' => 'name,sku,description', 'num_typos' => 2], $result['requestParams']);
        self::assertSame(['use_cache' => true, 'cache_ttl' => 300], $result['cacheParams']);
        self::assertArrayHasKey('relevanceSortBy', $result);
        self::assertNull($result['relevanceSortBy']);
    }

    public function test_view_models_expose_direct_matches_flag(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('isDirectMatchesFirstEnabled')->with(1)->willReturn(true);

        $result = $this->createSubject($config)->getConfig();

        self::assertTrue($result['directMatchesFirst']);
    }

    public function test_json_config_escapes_markup_in_admin_supplied_values(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $sortBy = "_eval([(name:=`</script><!--<script>a & 'b' \"c\"`):5]):desc";
        $requestParamsBuilder = $this->createStub(SearchRequestParamsBuilder::class);
        $requestParamsBuilder->method('getRelevanceSortBy')->willReturn($sortBy);

        $json = $this->createSubject(requestParamsBuilder: $requestParamsBuilder)->getJsonConfig();

        foreach (['<', '>', '&', "'"] as $character) {
            self::assertStringNotContainsString($character, $json);
        }
        self::assertSame($sortBy, json_decode($json, true)['relevanceSortBy']);
    }

    public function test_cross_sells_meta_lines_and_popular_searches_are_configured_per_store(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $this->schemaProvider->method('getFields')->willReturn([
            ['name' => 'taste', 'type' => 'string[]', 'facet' => true],
        ]);
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('isSuggestionIndexingEnabled')->willReturn(true);
        $config->method('getAutocompleteSuggestionCount')->willReturn(4);
        $config->method('getAutocompletePopularSearchCount')->with(1)->willReturn(6);
        $config->method('getAutocompleteProductMetaFields')->with(1)
            ->willReturn(['categories.lvl1', 'volume_percent', 'taste', 'bad field']);
        $config->method('isAutocompleteCrossSellEnabled')->with(1)->willReturn(true);
        $config->method('getAutocompleteCrossSellCount')->with(1)->willReturn(4);
        $config->method('getAutocompleteCrossSellFallbackAttribute')->with(1)->willReturn('taste');
        $config->method('getAutocompleteCrossSellFallbackSort')->with(1)->willReturn('sales_count:desc');
        $config->method('getAutocompleteCrossSellMetaFields')->with(1)->willReturn(['trade_name', 'taste']);

        $result = $this->createSubject($config)->getConfig();

        self::assertSame(['categories.lvl1', 'volume_percent', 'taste'], $result['productMetaFields']);
        self::assertSame(4, $result['crossSellCount']);
        self::assertSame('taste', $result['crossSellFallbackField']);
        self::assertSame('sales_count:desc', $result['crossSellFallbackSortBy']);
        self::assertSame(['trade_name', 'taste'], $result['crossSellMetaFields']);
        self::assertSame(6, $result['popularSearchCount']);
        self::assertSame(
            ['id', 'name', 'sku', 'url', 'image_url', 'final_price', 'price', 'categories.lvl1', 'volume_percent',
                'taste', 'crosssell_ids', 'trade_name'],
            $result['productFields'],
        );
    }

    public function test_suggestion_guards_are_passed_to_the_storefront(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getSuggestionMinCount')->willReturn(3);
        $config->method('getSuggestionMaxLength')->willReturn(60);
        $config->method('getSuggestionDenylist')->willReturn(['casino', 'ärger']);

        $result = $this->createSubject($config)->getConfig();

        self::assertSame(3, $result['suggestionMinCount']);
        self::assertSame(60, $result['suggestionMaxLength']);
        self::assertSame(['casino', 'ärger'], $result['suggestionDenylist']);
    }

    public function test_disabled_cross_sells_and_a_missing_suggestion_index_send_no_extra_searches(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isSuggestionIndexingEnabled')->willReturn(false);
        $config->method('getAutocompletePopularSearchCount')->willReturn(6);
        $config->method('isAutocompleteCrossSellEnabled')->willReturn(false);
        $config->method('getAutocompleteCrossSellCount')->willReturn(4);
        $config->method('getAutocompleteCrossSellFallbackAttribute')->willReturn('taste');

        $result = $this->createSubject($config)->getConfig();

        self::assertSame(0, $result['crossSellCount']);
        self::assertSame(0, $result['popularSearchCount']);
        self::assertSame([], $result['productMetaFields']);
        self::assertSame(['id', 'name', 'sku', 'url', 'image_url', 'final_price', 'price'], $result['productFields']);
    }

    public function test_cross_sell_fallback_needs_a_schema_field_and_a_sort(): void
    {
        $this->collectionNameResolver->method('resolve')->willReturn('collection');
        $this->schemaProvider->method('getFields')->willReturn([['name' => 'color', 'type' => 'string[]']]);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isAutocompleteCrossSellEnabled')->willReturn(true);
        $config->method('getAutocompleteCrossSellCount')->willReturn(4);
        $config->method('getAutocompleteCrossSellFallbackAttribute')->willReturn('missing_field');
        $config->method('getAutocompleteCrossSellFallbackSort')->willReturn('');

        $result = $this->createSubject($config)->getConfig();

        self::assertSame(4, $result['crossSellCount']);
        self::assertNull($result['crossSellFallbackField']);
        self::assertNull($result['crossSellFallbackSortBy']);
        self::assertContains('crosssell_ids', $result['productFields']);
    }
}
