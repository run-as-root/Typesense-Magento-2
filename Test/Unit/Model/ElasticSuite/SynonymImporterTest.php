<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\ElasticSuite;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\ElasticSuite\ElasticSuiteReader;
use RunAsRoot\TypeSense\Model\ElasticSuite\ImportReport;
use RunAsRoot\TypeSense\Model\ElasticSuite\StoreScope;
use RunAsRoot\TypeSense\Model\ElasticSuite\SynonymImporter;
use RunAsRoot\TypeSense\Model\ElasticSuite\ThesaurusMapper;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\Synonym;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTarget;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;

final class SynonymImporterTest extends TestCase
{
    /** @var list<int> */
    private array $thesaurusStoreIds = [0];

    private bool $hasTables = true;
    private ?SharedSynonymInterface $existing = null;

    /** @var array<string, SynonymInterface> synonyms of single collections by alias */
    private array $collectionSynonyms = [];

    /** @var array<string, string> */
    private array $publishFailures = [];

    /** @var list<SharedSynonymInterface> */
    private array $saved = [];

    /** @var list<SynonymInterface> */
    private array $deleted = [];

    private int $published = 0;

    public function test_a_thesaurus_for_all_store_views_becomes_one_synonym_in_the_default_scope(): void
    {
        $section = $this->import();

        self::assertCount(1, $this->saved);
        self::assertSame('es-thesaurus-3-1', $this->saved[0]->getTypesenseId());
        self::assertSame(SynonymInterface::TYPE_ONE_WAY, $this->saved[0]->getType());
        self::assertSame('zwetschke', $this->saved[0]->getRoot());
        self::assertSame(['zwetschge'], $this->saved[0]->getSynonyms());
        self::assertSame(['product', 'category'], $this->saved[0]->getEntityTypes());
        self::assertSame(['default' => [0]], $this->saved[0]->getScopes());
        self::assertSame(1, $this->published);
        self::assertSame(1, $section['created']);
    }

    public function test_assigned_store_views_become_the_scope(): void
    {
        $this->thesaurusStoreIds = [3, 7];

        $this->import();

        self::assertSame(['stores' => [3]], $this->saved[0]->getScopes());
    }

    public function test_the_store_option_limits_the_scope(): void
    {
        $this->import(storeCode: 'de');

        self::assertSame(['stores' => [3]], $this->saved[0]->getScopes());
    }

    public function test_an_unchanged_synonym_is_published_but_not_saved(): void
    {
        $this->existing = $this->existingSynonym(['zwetschge'], ['default' => [0]]);

        $section = $this->import();

        self::assertSame(1, $section['unchanged']);
        self::assertSame([], $this->saved);
        self::assertSame(1, $this->published);
    }

    public function test_changed_words_are_updated(): void
    {
        $this->existing = $this->existingSynonym(['old'], ['default' => [0]]);

        $section = $this->import();

        self::assertSame(1, $section['updated']);
        self::assertSame(['zwetschge'], $this->saved[0]->getSynonyms());
    }

    public function test_the_import_widens_a_scope_and_never_narrows_it(): void
    {
        $this->existing = $this->existingSynonym(['zwetschge'], ['stores' => [2]]);
        $this->import(storeCode: 'de');
        self::assertSame(['stores' => [2, 3]], $this->saved[0]->getScopes());

        $this->saved = [];
        $this->existing = $this->existingSynonym(['zwetschge'], ['websites' => [1]]);
        self::assertSame(1, $this->import(storeCode: 'de')['unchanged']);

        $this->existing = $this->existingSynonym(['zwetschge'], ['default' => [0]]);
        self::assertSame(1, $this->import(storeCode: 'de')['unchanged']);
        self::assertSame([], $this->saved);
    }

    public function test_the_import_adds_missing_entity_types(): void
    {
        $this->existing = $this->existingSynonym(['zwetschge'], ['default' => [0]])->setEntityTypes(['page', 'product']);

        self::assertSame(1, $this->import()['updated']);
        self::assertSame(['page', 'product', 'category'], $this->saved[0]->getEntityTypes());
    }

    public function test_synonyms_an_earlier_version_wrote_per_collection_are_replaced(): void
    {
        $former = $this->createStub(SynonymInterface::class);
        $this->collectionSynonyms = ['product_at' => $former];

        $this->import();

        self::assertCount(1, $this->saved);
        self::assertSame([$former], $this->deleted);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->collectionSynonyms = ['product_at' => $this->createStub(SynonymInterface::class)];

        $section = $this->import(dryRun: true);

        self::assertSame(1, $section['created']);
        self::assertSame([], $this->saved);
        self::assertSame([], $this->deleted);
        self::assertSame(0, $this->published);
    }

    public function test_a_thesaurus_outside_the_indexed_store_views_is_skipped(): void
    {
        $this->thesaurusStoreIds = [7];

        $section = $this->import();

        self::assertSame(
            ['store view(s) 7 not in scope' => ['thesaurus #3 "Zwetschke" group 1']],
            $section['skipped'],
        );
        self::assertSame([], $this->saved);
    }

    public function test_push_failure_is_reported_and_the_synonym_stays_saved(): void
    {
        $this->publishFailures = ['product_at' => 'Not found'];

        $section = $this->import();

        self::assertCount(1, $this->saved);
        self::assertSame(
            ['es-thesaurus-3-1 saved for product_at but not pushed (Not found); run the import again'],
            $section['notes'],
        );
    }

    public function test_missing_tables_skip_the_import_with_a_note(): void
    {
        $this->hasTables = false;

        self::assertSame(['ElasticSuite thesaurus tables not found, nothing to import'], $this->import()['notes']);
    }

    /**
     * @return array<string, mixed>
     */
    private function import(bool $dryRun = false, ?string $storeCode = null): array
    {
        $reader = $this->createStub(ElasticSuiteReader::class);
        $reader->method('hasTables')->willReturn($this->hasTables);
        $reader->method('getThesauri')->willReturn([
            ['thesaurus_id' => 3, 'name' => 'Zwetschke', 'type' => 'expansion', 'is_active' => true],
        ]);
        $reader->method('getThesaurusStoreIds')->willReturn([3 => $this->thesaurusStoreIds]);
        $reader->method('getExpandedTerms')->willReturn([
            ['thesaurus_id' => 3, 'term_id' => 1, 'term' => 'zwetschge'],
        ]);
        $reader->method('getReferenceTerms')->willReturn([
            ['thesaurus_id' => 3, 'term_id' => 1, 'term' => 'zwetschke'],
        ]);

        $storeScope = $this->createStub(StoreScope::class);
        $storeScope->method('getStores')->willReturnCallback(
            fn (?string $code): array => $code === 'de' ? [$this->store(3)] : [$this->store(2), $this->store(3)],
        );
        $repository = $this->createStub(SharedSynonymRepositoryInterface::class);
        $repository->method('getByTypesenseId')->willReturnCallback(
            fn (): SharedSynonymInterface => $this->existing ?? throw new NoSuchEntityException(),
        );
        $repository->method('save')->willReturnCallback(
            fn (SharedSynonymInterface $synonym): SharedSynonymInterface => $this->saved[] = $synonym,
        );
        $collectionSynonyms = $this->createStub(SynonymRepositoryInterface::class);
        $collectionSynonyms->method('getByTypesenseId')->willReturnCallback(
            fn (string $alias): SynonymInterface => $this->collectionSynonyms[$alias]
                ?? throw new NoSuchEntityException(),
        );
        $collectionSynonyms->method('delete')->willReturnCallback(function (SynonymInterface $synonym): void {
            $this->deleted[] = $synonym;
        });
        $factory = $this->createStub(SynonymFactory::class);
        $factory->method('create')->willReturn($this->synonym());
        $resolver = $this->createStub(SynonymTargetResolver::class);
        $resolver->method('resolve')->willReturn([
            new SynonymTarget('product', 2, 1, 'product_at'),
            new SynonymTarget('product', 3, 1, 'product_de'),
        ]);
        $publisher = $this->createStub(SharedSynonymPublisher::class);
        $publisher->method('publish')->willReturnCallback(function (): array {
            $this->published++;

            return $this->publishFailures;
        });

        $report = new ImportReport();
        (new SynonymImporter(
            $reader,
            new ThesaurusMapper(),
            $storeScope,
            $repository,
            $collectionSynonyms,
            $factory,
            $resolver,
            $publisher,
        ))->import($report, $dryRun, $storeCode);

        return $report->getSections()[ImportReport::SYNONYMS];
    }

    /**
     * @param list<string> $words
     * @param array<string, int[]> $scopes
     */
    private function existingSynonym(array $words, array $scopes): Synonym
    {
        return $this->synonym()
            ->setTypesenseId('es-thesaurus-3-1')
            ->setType(SynonymInterface::TYPE_ONE_WAY)
            ->setRoot('zwetschke')
            ->setSynonyms($words)
            ->setEntityTypes(['product', 'category'])
            ->setScopes($scopes);
    }

    private function store(int $id): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($id);
        $store->method('getWebsiteId')->willReturn(1);

        return $store;
    }

    private function synonym(): Synonym
    {
        return (new ReflectionClass(Synonym::class))->newInstanceWithoutConstructor();
    }
}
