<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Synonym;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\ResourceModel\Synonym as SynonymResource;
use RunAsRoot\TypeSense\Model\Synonym\CollectionSynonymMerger;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\Synonym;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymPusher;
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

    private ?SharedSynonymInterface $shared = null;

    /** @var list<SharedSynonymInterface> */
    private array $saved = [];

    /** @var array<string, array<string, string>> words by alias and Typesense ID, as the live collections have them */
    private array $live = [];

    /** @var list<string> aliases that reject new synonyms */
    private array $failing = [];

    /** @var list<string> */
    private array $pushed = [];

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
        self::assertSame(['es-1' => 'a,b'], $this->live['product_at']);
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
        self::assertSame([$this->saved[1]->getTypesenseId() => 'a,b'], $this->live['category_de']);
    }

    public function test_equal_synonyms_with_different_ids_are_merged_and_the_former_ids_removed(): void
    {
        $this->store('product_at', 'syn_a', ['a', 'b']);
        $this->store('product_de', 'syn_b', ['b', 'a']);

        $this->merge();

        self::assertCount(1, $this->saved);
        self::assertSame('syn_a', $this->saved[0]->getTypesenseId());
        self::assertSame(['syn_a' => 'a,b'], $this->live['product_de']);
    }

    public function test_ids_with_other_words_in_another_collection_keep_every_synonym_live(): void
    {
        $this->store('product_at', '1', ['a', 'b']);
        $this->store('product_at', '2', ['c', 'd']);
        $this->store('product_de', '1', ['c', 'd']);
        $this->store('product_de', '2', ['a', 'b']);

        $this->merge();

        self::assertEqualsCanonicalizing(['a,b', 'c,d'], array_values($this->live['product_at']));
        self::assertEqualsCanonicalizing(['a,b', 'c,d'], array_values($this->live['product_de']));
    }

    public function test_a_collection_that_rejects_the_shared_synonym_keeps_its_former_one(): void
    {
        $this->store('product_at', 'syn_a', ['a', 'b']);
        $this->store('product_de', 'syn_b', ['a', 'b']);
        $this->failing = ['product_de'];

        $result = $this->merge();

        self::assertSame(['product_de' => 'rejected'], $result['merged'][0]['failures']);
        self::assertSame(['syn_b' => 'a,b'], $this->live['product_de']);
    }

    public function test_an_id_that_a_shared_synonym_uses_is_skipped(): void
    {
        $this->sharedIds = ['es-1'];
        $this->store('product_at', 'es-1', ['a', 'b']);
        $this->store('product_de', 'es-1', ['a', 'b']);

        $result = $this->merge();

        self::assertSame(['merged' => [], 'covered' => 0, 'skipped' => ['es-1']], $result);
        self::assertSame(0, $this->deleted);
    }

    public function test_only_what_an_existing_shared_synonym_covers_is_merged_into_it(): void
    {
        $this->shared = $this->synonym()
            ->setTypesenseId('es-1')
            ->setType(SynonymInterface::TYPE_MULTI)
            ->setSynonyms(['b', 'a'])
            ->setEntityTypes(['product'])
            ->setScopes(['websites' => [1]]);
        $this->store('product_at', 'es-1', ['a', 'b']);
        $this->store('product_de', 'es-1', ['a', 'c']);
        $this->store('product_loewen', 'es-1', ['a', 'b']);

        $result = $this->merge();

        self::assertSame(['merged' => [], 'covered' => 1, 'skipped' => ['es-1']], $result);
        self::assertSame(1, $this->deleted);
    }

    public function test_imported_synonyms_merge_only_with_the_same_import_id(): void
    {
        $this->store('product_at', 'syn_a', ['a', 'b']);
        $this->store('product_de', 'es-thesaurus-3-1', ['a', 'b']);
        $this->store('product_loewen', 'es-thesaurus-3-1', ['a', 'b']);

        $this->merge();

        self::assertSame(
            [['syn_a', ['stores' => [1]]], ['es-thesaurus-3-1', ['stores' => [2, 3]]]],
            array_map(
                static fn (SharedSynonymInterface $synonym): array
                    => [$synonym->getTypesenseId(), array_filter($synonym->getScopes())],
                $this->saved,
            ),
        );
    }

    public function test_ids_that_differ_only_in_case_are_not_used_twice(): void
    {
        $this->store('product_at', 'Syn_A', ['a', 'b']);
        $this->store('product_at', 'syn_a', ['c', 'd']);

        $this->merge();

        self::assertSame('Syn_A', $this->saved[0]->getTypesenseId());
        self::assertNotSame('syn_a', strtolower($this->saved[1]->getTypesenseId()));
    }

    public function test_a_synonym_is_pushed_under_its_new_id_before_its_former_id_gets_other_words(): void
    {
        $this->store('product_at', '1', ['a', 'b']);
        $this->store('product_de', '2', ['a', 'b']);
        $this->store('product_de', '1', ['c', 'd']);

        $this->merge();

        self::assertSame('product_de c,d', $this->pushed[0]);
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
        $this->live[$alias][$typesenseId] = implode(',', $words);
    }

    /**
     * @return array{merged: list<array<string, mixed>>, covered: int, skipped: list<string>}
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
        $collectionSynonyms->method('getByTypesenseId')->willThrowException(new NoSuchEntityException());
        $collectionSynonyms->method('delete')->willReturnCallback(function (): void {
            $this->deleted++;
        });
        $sharedSynonyms = $this->createStub(SharedSynonymRepositoryInterface::class);
        $sharedSynonyms->method('getByTypesenseId')->willReturnCallback(
            function (string $id): SharedSynonymInterface {
                if ($this->shared?->getTypesenseId() === $id) {
                    return $this->shared;
                }
                foreach ($this->saved as $synonym) {
                    if ($synonym->getTypesenseId() === $id) {
                        return $synonym;
                    }
                }

                return in_array($id, $this->sharedIds, true) ? $this->synonym() : throw new NoSuchEntityException();
            },
        );
        $sharedSynonyms->method('save')->willReturnCallback(
            fn (SharedSynonymInterface $synonym): SharedSynonymInterface => $this->saved[] = $synonym,
        );
        $factory = $this->createStub(SynonymFactory::class);
        $factory->method('create')->willReturnCallback(fn (): Synonym => $this->synonym());
        $pusher = $this->createStub(SynonymPusher::class);
        $pusher->method('push')->willReturnCallback(function (SynonymInterface $synonym, string $alias): void {
            if (in_array($alias, $this->failing, true)) {
                throw new \RuntimeException('rejected');
            }
            $words = implode(',', $synonym->getSynonyms());
            $this->pushed[] = $alias . ' ' . $words;
            $this->live[$alias][$synonym->getTypesenseId()] = $words;
        });
        $pusher->method('delete')->willReturnCallback(function (string $id, string $alias): void {
            unset($this->live[$alias][$id]);
        });
        $publisher = new SharedSynonymPublisher(
            $resolver,
            $collectionSynonyms,
            $sharedSynonyms,
            $pusher,
            $this->createStub(TypeSenseConfigInterface::class),
            $this->createStub(LoggerInterface::class),
        );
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
