<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Synonym;

use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\EntityIndexerInterface;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use RunAsRoot\TypeSense\Model\Indexer\Suggestion\SuggestionEntityIndexer;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTarget;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;

final class SynonymTargetResolverTest extends TestCase
{
    private SynonymTargetResolver $sut;

    protected function setUp(): void
    {
        $indexer = $this->createStub(EntityIndexerInterface::class);
        $pool = new EntityIndexerPool([
            'product' => $indexer,
            'category' => $indexer,
            'suggestion' => $this->createStub(SuggestionEntityIndexer::class),
        ]);
        $storeResolver = $this->createStub(IndexableStoreResolver::class);
        $storeResolver->method('getStores')->willReturnCallback(fn (string $entityType): array => match ($entityType) {
            'product' => [$this->store(1, 1, 'at'), $this->store(2, 1, 'de'), $this->store(3, 2, 'loewen')],
            'category' => [$this->store(1, 1, 'at')],
        });
        $nameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $nameResolver->method('resolve')->willReturnCallback(
            static fn (string $entityType, string $storeCode): string => "{$entityType}_{$storeCode}",
        );

        $this->sut = new SynonymTargetResolver($pool, $storeResolver, $nameResolver);
    }

    /**
     * @param array<string, int[]> $scopes
     * @param list<string> $entityTypes
     * @param list<string> $expected
     * @dataProvider scopes
     */
    #[DataProvider('scopes')]
    public function test_resolves_the_collections_in_scope(array $scopes, array $entityTypes, array $expected): void
    {
        $synonym = $this->createStub(SharedSynonymInterface::class);
        $synonym->method('getScopes')->willReturn($scopes);
        $synonym->method('getEntityTypes')->willReturn($entityTypes);

        $aliases = array_map(
            static fn (SynonymTarget $target): string => $target->alias,
            $this->sut->resolve($synonym),
        );

        self::assertSame($expected, $aliases);
    }

    public static function scopes(): iterable
    {
        $both = ['product', 'category'];
        yield 'all store views, only where indexed' => [
            ['default' => [0]], $both, ['product_at', 'product_de', 'product_loewen', 'category_at'],
        ];
        yield 'website' => [['websites' => [1]], $both, ['product_at', 'product_de', 'category_at']];
        yield 'store view' => [['stores' => [2]], $both, ['product_de']];
        yield 'website and store view' => [
            ['websites' => [2], 'stores' => [1]], ['product'], ['product_at', 'product_loewen'],
        ];
        yield 'no scope' => [[], $both, []];
        yield 'entity types that are not indexed' => [['default' => [0]], ['suggestion', 'unknown'], []];
    }

    public function test_self_maintained_entities_are_not_offered(): void
    {
        self::assertSame(['product', 'category'], $this->sut->getEntityTypes());
        self::assertCount(4, $this->sut->getAll());
    }

    private function store(int $id, int $websiteId, string $code): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getWebsiteId')->willReturn($websiteId);
        $store->method('getCode')->willReturn($code);

        return $store;
    }
}
