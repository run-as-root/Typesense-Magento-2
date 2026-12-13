// Header search and GA4 helpers of listing-core.js.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const core = require(fileURLToPath(new URL('../../view/frontend/web/js/listing-core.js', import.meta.url)));

function acConfig(overrides = {}) {
    return Object.assign({
        minQueryLength: 3,
        searchUrl: 'https://shop.test/de/catalogsearch/result/',
        baseUrl: 'https://shop.test/de/',
        productCollection: 'p',
        categoryCollection: 'c',
        pageCollection: 'cms',
        suggestionCollection: 's',
        productCount: 4,
        categoryCount: 3,
        pageCount: 2,
        suggestionCount: 5,
        suggestionMinCount: 3,
        suggestionMaxLength: 60,
        suggestionDenylist: ['casino'],
        groupBy: null,
        highlight: true,
        showPrices: true,
        requestParams: { query_by: 'name,sku', infix: 'off' },
        directMatchesFirst: false,
        cacheParams: { use_cache: true },
        relevanceSortBy: null,
    }, overrides);
}

const product = (id, extra = {}) => ({
    document: Object.assign({ id: String(id), name: 'Gin ' + id, sku: 'S' + id, url: '/gin-' + id + '.html', final_price: 20, image_url: '/img/' + id + '.jpg' }, extra),
});

test('highlightSegments splits a snippet on mark tags into plain and marked text', () => {
    assert.deepEqual(core.highlightSegments('Wil<mark>liams</mark> Birne <mark>x</mark>'), [
        { key: 0, text: 'Wil', mark: false, plain: true },
        { key: 1, text: 'liams', mark: true, plain: false },
        { key: 2, text: ' Birne ', mark: false, plain: true },
        { key: 3, text: 'x', mark: true, plain: false },
    ]);
    // Markup inside the document is text, never parsed.
    assert.deepEqual(core.highlightSegments('<img src=x onerror=alert(1)><mark>Gin</mark>').map(s => s.text), [
        '<img src=x onerror=alert(1)>',
        'Gin',
    ]);
    assert.deepEqual(core.highlightSegments(''), []);
    assert.deepEqual(core.highlightSegments('a</mark>b<MARK>c'), [
        { key: 0, text: 'a', mark: false, plain: true },
        { key: 1, text: 'b', mark: false, plain: true },
        { key: 2, text: 'c', mark: true, plain: false },
    ]);
});

test('hitSegments reads the v26 highlight object or legacy highlights and falls back to the plain value', () => {
    const v26 = { highlight: { name: { snippet: '<mark>Gin</mark> Tonic' } } };
    const legacy = { highlights: [{ field: 'name', snippet: 'Dry <mark>Gin</mark>' }] };

    assert.deepEqual(core.hitSegments(v26, 'name', 'Gin Tonic', true).map(s => [s.text, s.mark]), [['Gin', true], [' Tonic', false]]);
    assert.deepEqual(core.hitSegments(legacy, 'name', 'Dry Gin', true).map(s => [s.text, s.mark]), [['Dry ', false], ['Gin', true]]);
    assert.deepEqual(core.hitSegments(v26, 'name', 'Gin Tonic', false), [{ key: 0, text: 'Gin Tonic', mark: false, plain: true }]);
    assert.deepEqual(core.hitSegments({}, 'name', 'Gin', true), [{ key: 0, text: 'Gin', mark: false, plain: true }]);
    assert.deepEqual(core.hitSegments({}, 'name', '', true), []);
});

test('searchResultUrl encodes the query and cmsPageUrl encodes each path segment', () => {
    assert.equal(
        core.searchResultUrl('https://shop.test/catalogsearch/result/', 'Gin & Tonic|50% #1'),
        'https://shop.test/catalogsearch/result/?q=Gin%20%26%20Tonic%7C50%25%20%231',
    );
    assert.equal(core.searchResultUrl('https://shop.test/catalogsearch/result/?x=1', 'a'), 'https://shop.test/catalogsearch/result/?x=1&q=a');
    assert.equal(core.cmsPageUrl('https://shop.test/de', 'service/faq ä'), 'https://shop.test/de/service/faq%20%C3%A4');
    assert.equal(core.cmsPageUrl('https://shop.test/de/', 'about-us'), 'https://shop.test/de/about-us');
});

test('flattenGroupedResult flattens grouped hits and counts products, not groups', () => {
    const grouped = { found: 2, found_docs: 5, grouped_hits: [{ hits: [product(1)] }, { hits: [product(2), product(3)] }] };

    const flat = core.flattenGroupedResult(grouped);
    assert.deepEqual(flat.hits.map(h => h.document.id), ['1', '2', '3']);
    assert.equal(flat.found, 5);
    assert.equal(grouped.hits, undefined, 'the response is not mutated');

    const plain = { found: 1, hits: [product(1)] };
    assert.equal(core.flattenGroupedResult(plain), plain);
});

test('buildAutocompleteSearches sends one multi search with only the configured sections', () => {
    const plan = core.buildAutocompleteSearches('  gin ', acConfig({ relevanceSortBy: '_text_match:desc', groupBy: 'variant_group', directMatchesFirst: true }));

    assert.deepEqual(plan.searches[0], {
        query_by: 'name,sku', infix: 'off', collection: 'p', q: 'gin', filter_by: 'visibility:[3,4]', per_page: 4,
        include_fields: 'id,name,sku,url,image_url,final_price,price,variant_group',
        sort_by: '_text_match:desc', group_by: 'variant_group', group_limit: 1,
    });
    assert.equal(plan.searches[1].enable_synonyms, false);
    assert.equal(plan.searches[1].group_by, 'variant_group');
    assert.deepEqual(plan.sources, { products: 0, direct: 1, suggestions: 2, categories: 3, pages: 4 });
    assert.deepEqual(plan.searches[2], {
        collection: 's', q: 'gin', query_by: 'q', filter_by: 'is_valid:=true && count:>=3', per_page: 5, enable_analytics: false,
    });
    assert.deepEqual(plan.searches[3], { collection: 'c', q: 'gin', query_by: 'name', filter_by: 'is_active:=true && level:>1', per_page: 3, enable_analytics: false });
    assert.deepEqual(plan.searches[4], { collection: 'cms', q: 'gin', query_by: 'title', filter_by: 'is_active:=true', per_page: 2, enable_analytics: false });

    const minimal = core.buildAutocompleteSearches('gin', acConfig({ categoryCollection: null, pageCollection: null, suggestionCollection: null }));
    assert.equal(minimal.searches[0].include_fields, 'id,name,sku,url,image_url,final_price,price');
    assert.equal(minimal.searches.length, 1);
    assert.equal(minimal.searches[0].group_by, undefined);
    assert.deepEqual(minimal.sources, { products: 0, direct: null, suggestions: null, categories: null, pages: null });
});

test('only the typed product query of the header search counts for the popular-queries analytics', () => {
    const plan = core.buildAutocompleteSearches('gin', acConfig({ directMatchesFirst: true }));

    assert.equal('enable_analytics' in plan.searches[0], false);
    assert.deepEqual(plan.searches.slice(1).map(search => search.enable_analytics), [false, false, false, false]);
    assert.equal(core.buildAutocompleteSearches('  ', acConfig()).searches[0].enable_analytics, false);
});

test('suggestions and popular searches show only checked, counted, unblocked plain terms', () => {
    const config = acConfig({ popularSearchCount: 6 });
    assert.equal(core.buildPopularSearch(acConfig({ suggestionMinCount: undefined, popularSearchCount: 6 })).filter_by, 'is_valid:=true && count:>=1');

    for (const [term, allowed] of [
        ['birne', true], ['schnaps 0,7 l', true], ['marillen-likör', true], [' ', false], ['x'.repeat(61), false],
        ['4711 0815', false], ['https://spam.example', false], ['www.spam.example', false], ['me@spam.example', false],
        ['Online-CASINO bonus', false],
    ]) {
        assert.equal(core.suggestionAllowed(term, config), allowed, term);
    }

    const chips = core.popularResults({ hits: [
        { document: { id: '2', q: 'casino', count: 900 } },
        { document: { id: '3', q: 'www.spam.example', count: 90 } },
        { document: { id: '1', q: 'birne', count: 9 } },
    ] }, config);
    assert.deepEqual(chips.map(chip => [chip.name, chip.index]), [['birne', 0]], 'indexes count shown chips only');

    const plan = core.buildAutocompleteSearches('bi', acConfig({ categoryCollection: null, pageCollection: null }));
    const rows = core.autocompleteResults([
        { found: 0, hits: [] },
        { hits: [{ document: { id: '1', q: 'birne' } }, { document: { id: '2', q: 'bingo casino' } }] },
    ], plan.sources, 'bi', config);
    assert.deepEqual(rows.sections.suggestions.map(row => row.name), ['birne']);
});

test('autocompleteResults builds ordered rows with highlights, URLs, prices and GA4 items', () => {
    const config = acConfig({ directMatchesFirst: true, groupBy: 'variant_group' });
    const plan = core.buildAutocompleteSearches('gin', config);
    const results = [
        { found: 2, found_docs: 3, grouped_hits: [{ hits: [Object.assign(product(1), { highlight: { name: { snippet: '<mark>Gin</mark> 1' } } })] }, { hits: [product(2, { final_price: 0 })] }] },
        { found: 1, grouped_hits: [{ hits: [product(2, { final_price: 0 })] }] },
        { hits: [{ document: { id: '9', q: 'gin tonic', count: 12 }, highlight: { q: { snippet: '<mark>gin</mark> tonic' } } }] },
        { hits: [{ document: { id: '5', name: 'Gin', url: '/spirits/gin.html' } }, { document: { id: '6', name: 'No URL' } }] },
        { hits: [{ document: { id: '7', title: 'Gin FAQ', url_key: 'gin-faq' } }, { document: { id: '8', title: '404', url_key: 'no-route' } }] },
    ];

    const result = core.autocompleteResults(results, plan.sources, 'gin', config);

    assert.equal(result.found, 3);
    assert.deepEqual(result.rows.map(r => [r.type, r.position, r.url]), [
        ['suggestion', 0, 'https://shop.test/de/catalogsearch/result/?q=gin%20tonic'],
        ['product', 1, '/gin-2.html'],
        ['product', 2, '/gin-1.html'],
        ['category', 3, '/spirits/gin.html'],
        ['page', 4, 'https://shop.test/de/gin-faq'],
    ]);
    assert.deepEqual(result.sections.products.map(r => r.key), ['product-2', 'product-1']);
    const [direct, first] = result.sections.products;
    assert.equal(direct.price, null, 'a price of 0 is never shown');
    assert.equal(direct.hasPrice, false);
    assert.equal('price' in direct.item, false, 'nor sent to GA4');
    assert.equal(first.price, 20);
    assert.equal(first.hasImage, true);
    assert.equal(first.domId, 'typesense-ac-option-2');
    assert.deepEqual(first.segments.map(s => s.text), ['Gin', ' 1']);
    assert.deepEqual(first.item, { item_id: 'S1', item_name: 'Gin 1', price: 20, index: 1, item_list_name: 'search_suggestions' });
    assert.equal(result.sections.suggestions[0].item, null);
    assert.equal(result.sections.suggestions[0].name, 'gin tonic');
});

test('autocompleteResults leaves prices out of rows and GA4 items when prices are hidden', () => {
    const config = acConfig({ showPrices: false, categoryCollection: null, pageCollection: null, suggestionCollection: null });
    const plan = core.buildAutocompleteSearches('gin', config);

    const [row] = core.autocompleteResults([{ found: 1, hits: [product(1)] }], plan.sources, 'gin', config).rows;

    assert.equal(row.price, null);
    assert.equal(row.hasPrice, false);
    assert.equal('price' in row.item, false);
});

test('autocompleteResults throws on a failed product search and drops failed side sections', () => {
    const config = acConfig({ pageCollection: null });
    const plan = core.buildAutocompleteSearches('gin', config);

    assert.throws(() => core.autocompleteResults([{ code: 404, error: 'Not found' }, { hits: [] }, { hits: [] }], plan.sources, 'gin', config), (error) => error.code === 404);
    assert.throws(() => core.autocompleteResults([], plan.sources, 'gin', config));

    const result = core.autocompleteResults(
        [{ found: 1, hits: [product(1)] }, { code: 404, error: 'Not found' }, { code: 400, error: 'Bad' }],
        plan.sources, 'gin', config,
    );
    assert.deepEqual(result.rows.map(r => r.type), ['product']);
});

test('suggestionClickDetail describes the clicked row for tracking', () => {
    const config = acConfig({ categoryCollection: null, pageCollection: null, suggestionCollection: null });
    const plan = core.buildAutocompleteSearches('gin', config);
    const [row] = core.autocompleteResults([{ found: 1, hits: [product(1)] }], plan.sources, 'gin', config).rows;

    assert.deepEqual(core.suggestionClickDetail(row, 'gin'), {
        type: 'product', term: 'gin', name: 'Gin 1', url: '/gin-1.html', index: 0, item: row.item, document: row.document,
    });
    assert.deepEqual(
        core.suggestionClickDetail({ type: 'category', name: 'Gin', url: '/gin.html', index: 2, item: null }, 'gin'),
        { type: 'category', term: 'gin', name: 'Gin', url: '/gin.html', index: 2 },
    );
});

test('filterChanges lists added and removed facet values and price ranges', () => {
    const prev = { filters: { color: ['Red', 'Blue'] }, price: { min: 10, max: 50 } };
    const next = { filters: { color: ['Blue', 'Green, dark'], size: ['L'] }, price: null };

    assert.deepEqual(core.filterChanges(prev, next), {
        added: [{ field: 'color', value: 'Green, dark' }, { field: 'size', value: 'L' }],
        removed: [{ field: 'color', value: 'Red' }, { field: 'price', value: '10-50' }],
    });
    assert.deepEqual(core.filterChanges({ filters: {}, price: { min: 1, max: 2 } }, { filters: {}, price: { min: 1, max: 3 } }), {
        added: [{ field: 'price', value: '1-3' }],
        removed: [],
    });
    assert.deepEqual(core.filterChanges(next, next), { added: [], removed: [] });
});

test('the GA4 tracker precedes every push with an ecommerce reset', () => {
    const tracker = core.createGa4Tracker();
    const item = { item_id: 'S1', item_name: 'Gin', index: 0, item_list_name: 'Gin' };

    assert.deepEqual(tracker.events('typesense:select-item', { item, index: 0, listName: 'Gin' }), [
        { ecommerce: null },
        { event: 'select_item', ecommerce: { item_list_name: 'Gin', items: [item] } },
    ]);
    assert.deepEqual(tracker.events('typesense:sort-change', { sort: 'price:asc', previous: '' }), [
        { ecommerce: null },
        { event: 'sorting_interaction', sorting_option: 'price:asc' },
    ]);
    assert.deepEqual(tracker.events('typesense:sort-change', { sort: '', previous: 'price:asc' })[1].sorting_option, 'relevance');
    assert.deepEqual(tracker.events('typesense:filter-change', {
        added: [{ field: 'color', value: 'Red' }, { field: 'price', value: '10-50' }],
        removed: [{ field: 'size', value: 'L' }],
    }), [
        { ecommerce: null },
        { event: 'filter_interaction', filter_type: 'color', filter_value: 'Red' },
        { ecommerce: null },
        { event: 'filter_interaction', filter_type: 'price', filter_value: '10-50' },
        { ecommerce: null },
        { event: 'filter_interaction', filter_type: 'filter_deactivation', filter_value: '' },
    ]);
    assert.deepEqual(tracker.events('typesense:unknown', {}), []);
});

test('search_suggestion_click carries the term, the path and an ecommerce item only for products', () => {
    const tracker = core.createGa4Tracker();
    const item = { item_id: 'S1', item_name: 'Gin', price: 20, index: 0, item_list_name: 'search_suggestions' };

    assert.deepEqual(tracker.events('typesense:suggestion-click', {
        type: 'product', term: 'gin', name: 'Gin', url: 'https://shop.test/de/gin.html?x=1', index: 0, item,
    }), [
        { ecommerce: null },
        {
            event: 'search_suggestion_click', search_term: 'gin', suggestion_type: 'product', suggestion_name: 'Gin',
            suggestion_url: '/de/gin.html', index: 0, ecommerce: { item_list_name: 'search_suggestions', items: [item] },
        },
    ]);
    assert.deepEqual(tracker.events('typesense:suggestion-click', { type: 'category', term: 'gin', name: 'Gin', url: '/spirits/gin.html', index: 1 }), [
        { ecommerce: null },
        { event: 'search_suggestion_click', search_term: 'gin', suggestion_type: 'category', suggestion_name: 'Gin', suggestion_url: '/spirits/gin.html', index: 1 },
    ]);
});

test('view_item_list is pushed once per listing state and never for empty results', () => {
    const tracker = core.createGa4Tracker();
    const items = [{ item_id: 'S1', item_name: 'Gin', index: 0, item_list_name: 'Gin' }];
    const detail = (stateKey, list = items) => ({ context: 'category', listName: 'Gin', page: 1, stateKey, items: list });

    assert.deepEqual(tracker.events('typesense:results', detail('?color=Red')), [
        { ecommerce: null },
        { event: 'view_item_list', ecommerce: { item_list_name: 'Gin', items } },
    ]);
    assert.deepEqual(tracker.events('typesense:results', detail('?color=Red')), [], 'same state: no second push');
    assert.equal(tracker.events('typesense:results', detail('?color=Red&page=2')).length, 2);
    assert.equal(tracker.events('typesense:results', detail('?color=Red')).length, 2, 'back to an earlier state counts again');
    assert.deepEqual(tracker.events('typesense:results', detail('?q=none', [])), []);
});

test('autocomplete product searches request the configured product fields plus the group-by field', () => {
    const plan = core.buildAutocompleteSearches('gin', acConfig({
        productFields: ['id', 'name', 'brand', 'variant_group'], groupBy: 'variant_group', directMatchesFirst: true,
    }));

    assert.equal(plan.searches[0].include_fields, 'id,name,brand,variant_group');
    assert.equal(plan.searches[1].include_fields, 'id,name,brand,variant_group');

    const legacy = core.buildAutocompleteSearches('gin', acConfig({ productFields: undefined, groupBy: 'variant_group' }));
    assert.equal(legacy.searches[0].include_fields, 'id,name,sku,url,image_url,final_price,price,variant_group');
});

test('autocomplete product searches return only the fields the rows and GA4 items read', () => {
    const plan = core.buildAutocompleteSearches('gin', acConfig({ directMatchesFirst: true }));
    const fields = plan.searches[0].include_fields.split(',');
    const config = acConfig({ categoryCollection: null, pageCollection: null, suggestionCollection: null });
    const full = { id: '1', name: 'Gin', sku: ['S1'], url: '/gin.html', image_url: '/gin.jpg', final_price: 20, price: 20, description: 'long', children: [{ id: 2 }] };
    const trimmed = Object.fromEntries(Object.entries(full).filter(([key]) => fields.includes(key)));
    const rowsOf = doc => core.autocompleteResults([{ found: 1, hits: [{ document: doc }] }], { products: 0, direct: null, suggestions: null, categories: null, pages: null }, 'gin', config).rows
        .map(({ document, ...row }) => row);

    assert.deepEqual(rowsOf(trimmed), rowsOf(full));
    assert.equal(fields.includes('children'), false);
    assert.equal(fields.includes('description'), false);
    assert.equal(plan.searches[1].include_fields, plan.searches[0].include_fields);
});

test('metaLine joins the configured fields with " · " and shows values the way the shop prints them', () => {
    const doc = {
        'categories.lvl1': ['Spirits > Old Varieties', 'News > Summer'],
        categories: ['Spirits', 'Old Varieties'],
        volume_percent: ['42.0 %', '40.0 %'],
        taste: ['', 'Pear'],
        weight: 0.750,
        strength: 42.50,
        size: '10.00 cl',
        version: '1.05',
        empty: [],
        nested: { a: 1 },
    };

    assert.equal(core.metaLine(doc, ['categories.lvl1', 'volume_percent', 'taste']), 'Old Varieties · 42 % · Pear');
    assert.equal(core.metaLine(doc, ['categories', 'weight', 'strength', 'size', 'version']), 'Spirits · 0.75 · 42.5 · 10 cl · 1.05');
    assert.equal(core.metaLine(doc, ['missing', 'empty', 'nested', 'bad field', 'taste']), 'Pear');
    assert.equal(core.metaLine(doc, []), '');
    assert.equal(core.metaLine(doc, undefined), '');
    assert.equal(core.metaLine(null, ['taste']), '');
});

test('autocompleteResults gives product rows their meta line and document id and returns the top hit', () => {
    const config = acConfig({ categoryCollection: null, pageCollection: null, suggestionCollection: null, productMetaFields: ['type', 'volume_percent'] });
    const plan = core.buildAutocompleteSearches('gin', config);

    const result = core.autocompleteResults(
        [{ found: 2, hits: [product(1, { type: ['Gin'], volume_percent: ['41.0 %'] }), product(2)] }],
        plan.sources, 'gin', config,
    );

    assert.deepEqual(result.sections.products.map(r => [r.id, r.meta, r.hasMeta]), [['1', 'Gin · 41 %', true], ['2', '', false]]);
    assert.equal(result.topDocument.id, '1');
    assert.equal(core.autocompleteResults([{ found: 0, hits: [] }], plan.sources, 'gin', config).topDocument, null);
});

test('buildCrossSellSearches asks for the top hit\'s salable cross-sells and best sellers sharing its fallback value', () => {
    const config = acConfig({
        productFields: ['id', 'name', 'url', 'taste', 'crosssell_ids'],
        crossSellCount: 4, crossSellFallbackField: 'taste', crossSellFallbackSortBy: 'sales_count:desc',
    });
    const top = { id: '1', crosssell_ids: [7, 2, 9, 'x', -1], taste: ['Pear', 'Bad`Value', 'Quince'] };

    const plan = core.buildCrossSellSearches(top, ['1', '2', '3'], config);

    assert.deepEqual(plan.searches, [
        {
            collection: 'p', q: '*', include_fields: 'id,name,url,taste,crosssell_ids', enable_analytics: false, per_page: 2,
            filter_by: 'id:[`7`,`9`] && in_stock:=true && visibility:[2,4]',
        },
        {
            collection: 'p', q: '*', include_fields: 'id,name,url,taste,crosssell_ids', enable_analytics: false, per_page: 4,
            filter_by: 'taste:=[`Pear`,`Quince`] && in_stock:=true && visibility:[2,4] && id:!=[`1`,`2`,`3`,`7`,`9`]',
            sort_by: 'sales_count:desc',
        },
    ]);
    assert.deepEqual(plan.sources, { crossSells: 0, fallback: 1, order: ['7', '9'], count: 4 });
    assert.equal(typeof plan.key, 'string');
});

test('buildCrossSellSearches sends only what the top hit and the config allow', () => {
    const config = acConfig({ crossSellCount: 4, crossSellFallbackField: null });

    const linkedOnly = core.buildCrossSellSearches({ id: '1', crosssell_ids: [5] }, ['1'], config);
    assert.deepEqual(linkedOnly.sources, { crossSells: 0, fallback: null, order: ['5'], count: 4 });
    assert.equal(linkedOnly.searches[0].sort_by, undefined);

    const unsorted = core.buildCrossSellSearches({ id: '1', taste: 'Pear' }, ['1'], acConfig({ crossSellCount: 2, crossSellFallbackField: 'taste' }));
    assert.deepEqual(unsorted.sources, { crossSells: null, fallback: 0, order: [], count: 2 });
    assert.equal('sort_by' in unsorted.searches[0], false);

    assert.equal(core.buildCrossSellSearches({ id: '1' }, ['1'], config), null, 'nothing linked, no fallback');
    assert.equal(core.buildCrossSellSearches({ id: '1', taste: [] }, ['1'], acConfig({ crossSellCount: 4, crossSellFallbackField: 'taste' })), null);
    assert.equal(core.buildCrossSellSearches({ id: '1', crosssell_ids: [5] }, ['1'], acConfig({ crossSellCount: 0 })), null);
    assert.equal(core.buildCrossSellSearches(null, [], config), null);
});

test('crossSellResults keeps the link order, fills up with fallback products and caps the cards', () => {
    const config = acConfig({ crossSellMetaFields: ['type', 'taste'] });
    const sources = { crossSells: 0, fallback: 1, order: ['9', '7'], count: 3 };
    const results = [
        { hits: [product(7, { type: ['Brandy'], taste: ['Pear'] }), product(9)] },
        { hits: [product(9), product(4, { url: '' }), product(5), product(6)] },
    ];

    const cards = core.crossSellResults(results, sources, config);

    assert.deepEqual(cards.map(c => [c.key, c.type, c.index, c.url]), [
        ['crosssell-9', 'crosssell', 0, '/gin-9.html'],
        ['crosssell-7', 'crosssell', 1, '/gin-7.html'],
        ['crosssell-5', 'crosssell', 2, '/gin-5.html'],
    ]);
    assert.deepEqual(cards.map(c => [c.meta, c.hasMeta]), [['', false], ['Brandy · Pear', true], ['', false]]);
    assert.equal(cards[1].hasImage, true);
    assert.equal(cards[1].price, 20);
    assert.deepEqual(cards[1].item, { item_id: 'S7', item_name: 'Gin 7', price: 20, index: 1, item_list_name: 'search_suggestions' });

    const failedLinks = core.crossSellResults([{ code: 400, error: 'Bad' }, { hits: [product(5)] }], sources, config);
    assert.deepEqual(failedLinks.map(c => c.key), ['crosssell-5']);
    assert.deepEqual(core.crossSellResults([], { crossSells: null, fallback: null, order: [], count: 4 }, config), []);
});

test('popular searches are the store\'s most counted queries, linked to the search page', () => {
    const config = acConfig({ popularSearchCount: 6 });

    assert.deepEqual(core.buildPopularSearch(config), {
        collection: 's', q: '*', query_by: 'q', filter_by: 'is_valid:=true && count:>=3', sort_by: 'count:desc', per_page: 6,
        enable_analytics: false,
    });
    assert.equal(core.buildPopularSearch(acConfig({ popularSearchCount: 0 })), null);
    assert.equal(core.buildPopularSearch(acConfig({ popularSearchCount: 6, suggestionCollection: null })), null);

    const chips = core.popularResults({ hits: [{ document: { id: '3', q: 'gin & tonic', count: 40 } }, { document: { id: '4', q: '', count: 2 } }] }, config);
    assert.deepEqual(chips.map(c => [c.key, c.type, c.name, c.url, c.index]), [
        ['popular-3', 'popular', 'gin & tonic', 'https://shop.test/de/catalogsearch/result/?q=gin%20%26%20tonic', 0],
    ]);
    assert.deepEqual(core.popularResults({ code: 404, error: 'Not found' }, config), []);
    assert.deepEqual(core.popularResults(undefined, config), []);
});

test('buildAutocompleteSearches drops the vector query of a hybrid search without a query', () => {
    const requestParams = {
        query_by: 'name,sku,embedding', query_by_weights: '10,9,0', infix: 'off',
        vector_query: 'embedding:([], alpha: 0.3)', exclude_fields: 'embedding',
    };

    for (const q of ['', '*']) {
        const product = core.buildAutocompleteSearches(q, acConfig({ requestParams })).searches[0];
        assert.equal(product.vector_query, undefined);
        assert.equal(product.query_by, 'name,sku');
        assert.equal(product.query_by_weights, '10,9');
        assert.equal(product.infix, 'off');
        assert.equal(product.exclude_fields, 'embedding', 'the vectors stay out of the hits');
    }

    const keyword = core.buildAutocompleteSearches('gin', acConfig({ requestParams })).searches[0];
    assert.equal(keyword.vector_query, 'embedding:([], alpha: 0.3)');
    assert.equal(keyword.query_by, 'name,sku,embedding');
});

test('autocomplete converts card prices and analytics together', () => {
    const config = acConfig({ currencyRate: 1.25, directMatchesFirst: false });
    const plan = core.buildAutocompleteSearches('gin', config);
    const results = [{ found: 1, hits: [product(1, { final_price: 8 })] }];
    const [card] = core.autocompleteResults(results, plan.sources, 'gin', config).sections.products;
    assert.equal(card.price, 10);
    assert.equal(card.item.price, 10);
});
