<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Plugin\CatalogSearch;

use Magento\Catalog\Model\Layer\Resolver;
use Magento\CatalogSearch\Controller\Result\Index;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Search\Model\Query;
use Magento\Search\Model\QueryFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Plugin\CatalogSearch\CacheableSearchResultPlugin;

final class CacheableSearchResultPluginTest extends TestCase
{
    private TypeSenseConfigInterface&Stub $config;
    private RequestInterface&Stub $request;
    private Resolver&MockObject $layerResolver;
    private PageFactory&MockObject $pageFactory;
    private Query&MockObject $query;
    private Index $controller;
    private CacheableSearchResultPlugin $sut;

    protected function setUp(): void
    {
        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->request = $this->createStub(RequestInterface::class);
        $this->layerResolver = $this->createMock(Resolver::class);
        $this->pageFactory = $this->createMock(PageFactory::class);
        $this->query = $this->createPartialMock(Query::class, ['saveIncrementalPopularity']);
        $this->query->expects(self::never())->method('saveIncrementalPopularity');
        $this->query->setRedirect('');
        $queryFactory = $this->createStub(QueryFactory::class);
        $queryFactory->method('get')->willReturn($this->query);
        $this->controller = $this->createStub(Index::class);

        $this->sut = new CacheableSearchResultPlugin(
            $this->config,
            $this->request,
            $this->layerResolver,
            $this->pageFactory,
            $queryFactory,
        );
    }

    public function test_search_controller_returns_cacheable_page_without_popularity_write_when_enabled(): void
    {
        $this->enable(true, true, true);
        $this->setRequestParams(['q' => 'kirschbrand']);
        $page = $this->expectCacheablePage();

        $result = $this->sut->aroundExecute($this->controller, static function (): void {
            self::fail('The core search controller must not run.');
        });

        self::assertSame($page, $result);
    }

    /** @dataProvider fallThroughProvider */
    #[DataProvider('fallThroughProvider')]
    public function test_search_controller_falls_through_when_disabled_or_query_empty(
        bool $moduleEnabled,
        bool $instantSearchEnabled,
        bool $cacheableEnabled,
        ?string $query,
    ): void {
        $this->enable($moduleEnabled, $instantSearchEnabled, $cacheableEnabled);
        $this->setRequestParams(['q' => $query]);

        $this->assertFallsThroughToCore();
    }

    /** @return array<string, array{bool, bool, bool, ?string}> */
    public static function fallThroughProvider(): array
    {
        return [
            'module disabled' => [false, true, true, 'kirschbrand'],
            'instant search disabled' => [true, false, true, 'kirschbrand'],
            'cacheable search page disabled' => [true, true, false, 'kirschbrand'],
            'query missing' => [true, true, true, null],
            'query blank' => [true, true, true, '   '],
        ];
    }

    public function test_search_term_with_redirect_url_falls_through_to_core_redirect(): void
    {
        $this->enable(true, true, true);
        $this->setRequestParams(['q' => 'gin']);
        $this->query->setRedirect('https://prinz.test/gin.html');

        $this->assertFallsThroughToCore();
    }

    public function test_listing_state_and_configured_facet_params_keep_the_page_cacheable(): void
    {
        $this->enable(true, true, true);
        $this->config->method('getFacetFilters')->willReturn(['color', 'is.new']);
        $this->setRequestParams([
            'q' => 'gin', 'page' => '2', 'sort' => 'price_asc', 'limit' => '24', 'price' => '10-50',
            'cat' => '12|34', 'color' => 'Rot|Blau', 'is_new' => 'true',
        ]);
        $page = $this->expectCacheablePage();

        self::assertSame($page, $this->sut->aroundExecute($this->controller, static fn () => 'core result'));
    }

    public function test_magento_page_param_keeps_the_page_cacheable(): void
    {
        $this->enable(true, true, true);
        $this->setRequestParams(['q' => 'gin', 'p' => '2']);
        $page = $this->expectCacheablePage();

        self::assertSame($page, $this->sut->aroundExecute($this->controller, static fn () => 'core result'));
    }

    /** @dataProvider unknownParamProvider */
    #[DataProvider('unknownParamProvider')]
    public function test_unknown_params_fall_through_to_the_uncached_core_page(array $params): void
    {
        $this->enable(true, true, true);
        $this->config->method('getFacetFilters')->willReturn(['color']);
        $this->setRequestParams($params);

        $this->assertFallsThroughToCore();
    }

    /** @return array<string, array{array<int|string, string>}> */
    public static function unknownParamProvider(): array
    {
        return [
            'cache buster' => [['q' => 'gin', 'x' => '1']],
            'unconfigured facet' => [['q' => 'gin', 'size' => 'XL']],
            // The category facet is read from `cat` only.
            'old category path facet' => [['q' => 'gin', 'categories_lvl0' => 'Gin']],
            'numeric key' => [['q' => 'gin', 0 => 'junk']],
        ];
    }

    /** @param array<int|string, string|null> $params */
    private function setRequestParams(array $params): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default,
        );
        $this->request->method('getParams')->willReturn($params);
    }

    private function expectCacheablePage(): Page
    {
        $this->layerResolver->expects(self::once())->method('create')->with(Resolver::CATALOG_LAYER_SEARCH);
        $page = $this->createMock(Page::class);
        $page->expects(self::once())->method('addHandle')->with('typesense_cacheable_search_result');
        $this->pageFactory->expects(self::once())->method('create')->willReturn($page);

        return $page;
    }

    private function assertFallsThroughToCore(): void
    {
        $this->pageFactory->expects(self::never())->method('create');
        $this->layerResolver->expects(self::never())->method('create');

        self::assertSame('core result', $this->sut->aroundExecute($this->controller, static fn () => 'core result'));
    }

    private function enable(bool $module, bool $instantSearch, bool $cacheable): void
    {
        $this->config->method('isEnabled')->willReturn($module);
        $this->config->method('isInstantSearchEnabled')->willReturn($instantSearch);
        $this->config->method('isCacheableSearchPageEnabled')->willReturn($cacheable);
    }
}
