<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Synonym;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\ResourceModel\Synonym as SynonymResource;
use RunAsRoot\TypeSense\Model\Synonym\CollectionSynonymMerger;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\Synonym;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTarget;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;

/** Website 1 has the store views at (1) and de (2), website 2 has loewen (3) and loewen_de (4). */
final class CollectionSynonymMergerTest extends TestCase
{
    /** @var list<SynonymTarget> */
    private array $targets = [];

    /** @var array<string, list<SynonymInterface>> */
    private array $stored = [];

    /** @var list<string> Typesense IDs of existing shared synonyms */
    private array $sharedIds = [];

    /** @var list<SharedSynonymInterface> */
    private array $saved = [];

    /** @var list<string> */
    private array $withdrawn = [];

    private int $deleted = 0;

    protected function setUp(): void
    {
        foreach (['product', 'category'] as $entityType) {
            foreach ([['at', 1, 1], ['de', 2, 1], ['loewen', 3, 2], ['loewen_de', 4, 2]] as [$code, $storeId, $websiteId]) {
                $this->targets[] = new SynonymTarget($entityType, $storeId, $websiteId, "{$entityType}_{$code}");
            }
        }
    }

    public function test_a_synonym_in_every_collection_becomes_one_for_all_store_views(): void
    {
        foreach ($this->targets as $target) {
            $this->store($target->alias, 'es-1', ['a', 'b']);
        }

        $result = $this->merge();

        self::assertCount(1, $this->saved);
        self::assertSame('es-1', $this->saved[0]->getTypesenseId());
        self::assertSame(['default' => [0]], $this->saved[0]->getScopes());
        self::assertSame(['product', 'category'], $this->saved[0]->getEntityTypes());
        self::assertSame(8, $result['merged'][0]['count']);
        self::assertSame(8, $this->deleted);
        self::assertSame([], $this->withdrawn);
    }

    public function test_covered_websites_and_single_store_views_are_told_apart(): void
    {
        foreach (['product_de', 'product_loewen', 'product_loewen_de'] as $alias) {
            $this->store($alias, 'es-1', ['a', 'b']);
        }

        $this->merge();

        self::assertCount(1, $this->saved);
        self::assertSame(['websites' => [2], 'stores' => [2]], $this->saved[0]->getScopes());
        self::assertSame(['product'], $this->saved[0]->getEntityTypes());
    }

    public function test_entity_types_with_different_store_views_are_kept_apart(): void
    {
        $this->store('product_at', 'es-1', ['a', 'b']);
        $this->store('product_de', 'es-1', ['a', 'b']);
        $this->store('category_de', 'es-1', ['a', 'b']);

        $this->merge();

        self::assertCount(2, $this->saved);
        self::assertSame(
            [[['product'], ['websites' => [1]]], [['category'], ['stores' => [2]]]],
            array_map(
                static fn (SharedSynonymInterface $synonym): array
                    => [$synonym->getEntityTypes(), $synonym->getScopes()],
                $this->saved,
            ),
        );
        self::assertNotSame('es-1', $this->saved[1]->getTypesenseId());
        self::assertSame(['es-1 category_de'], $this->withdrawn);
    }

    public function test_equal_synonyms_with_different_ids_are_merged_and_the_former_ids_removed(): void
    {
        $this->store('product_at', 'syn_a', ['a', 'b']);
        $this->store('product_de', 'syn_b', ['b', 'a']);

        $this->merge();

        self::assertCount(1, $this->saved);
        self::assertSame('syn_a', $this->saved[0]->getTypesenseId());
        self::assertSame(['syn_b product_de'], $this->withdrawn);
    }

    public function test_an_id_that_a_shared_synonym_uses_is_skipped(): void
    {
        $this->sharedIds = ['es-1'];
        $this->store('product_at', 'es-1', ['a', 'b']);
        $this->store('product_de', 'es-1', ['a', 'b']);

        $result = $this->merge();

        self::assertSame(['merged' => [], 'skipped' => ['es-1']], $result);
        self::assertSame(0, $this->deleted);
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $this->store('product_at', 'es-1', ['a', 'b']);

        $result = $this->merge(dryRun: true);

        self::assertCount(1, $result['merged']);
        self::assertSame([], $this->saved);
        self::assertSame(0, $this->deleted);
    }

    /**
     * @param list<string> $words
     */
    private function store(string $alias, string $typesenseId, array $words): void
    {
        $this->stored[$alias][] = $this->synonym()
            ->setCollectionName($alias)
            ->setTypesenseId($typesenseId)
            ->setType(SynonymInterface::TYPE_MULTI)
            ->setSynonyms($words);
    }

    /**
     * @return array{merged: list<array<string, mixed>>, skipped: list<string>}
     */
    private function merge(bool $dryRun = false): array
    {
        $resolver = $this->createStub(SynonymTargetResolver::class);
        $resolver->method('getAll')->willReturn($this->targets);
        $resolver->method('resolve')->willReturnCallback(
            fn (SharedSynonymInterface $synonym): array => array_values(array_filter(
                $this->targets,
                static fn (SynonymTarget $target): bool
                    => in_array($target->entityType, $synonym->getEntityTypes(), true)
                    && (isset($synonym->getScopes()['default'])
                        || in_array($target->websiteId, $synonym->getScopes()['websites'] ?? [], true)
                        || in_array($target->storeId, $synonym->getScopes()['stores'] ?? [], true)),
            )),
        );
        $collectionSynonyms = $this->createStub(SynonymRepositoryInterface::class);
        $collectionSynonyms->method('getByCollection')->willReturnCallback(
            fn (string $alias): array => $this->stored[$alias] ?? [],
        );
        $collectionSynonyms->method('delete')->willReturnCallback(function (): void {
            $this->deleted++;
        });
        $sharedSynonyms = $this->createStub(SharedSynonymRepositoryInterface::class);
        $sharedSynonyms->method('getByTypesenseId')->willReturnCallback(
            fn (string $id): SharedSynonymInterface => in_array($id, $this->sharedIds, true)
                ? $this->synonym()
                : throw new NoSuchEntityException(),
        );
        $sharedSynonyms->method('save')->willReturnCallback(
            fn (SharedSynonymInterface $synonym): SharedSynonymInterface => $this->saved[] = $synonym,
        );
        $factory = $this->createStub(SynonymFactory::class);
        $factory->method('create')->willReturnCallback(fn (): Synonym => $this->synonym());
        $publisher = $this->createStub(SharedSynonymPublisher::class);
        $publisher->method('withdraw')->willReturnCallback(function (string $id, array $targets): array {
            $this->withdrawn[] = $id . ' ' . $targets[0]->alias;

            return [];
        });
        $resource = $this->createStub(SynonymResource::class);
        $resource->method('getConnection')->willReturn($this->createStub(AdapterInterface::class));

        return (new CollectionSynonymMerger(
            $resolver,
            $collectionSynonyms,
            $sharedSynonyms,
            $factory,
            $publisher,
            $resource,
        ))->merge($dryRun);
    }

    private function synonym(): Synonym
    {
        return (new ReflectionClass(Synonym::class))->newInstanceWithoutConstructor();
    }
}
