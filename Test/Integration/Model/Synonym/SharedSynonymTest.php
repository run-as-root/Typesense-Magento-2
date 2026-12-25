<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Integration\Model\Synonym;

use Magento\Store\Api\StoreRepositoryInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Synonym\CollectionSynonymMerger;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;
use RunAsRoot\TypeSense\Test\Integration\MagentoTestCase;

final class SharedSynonymTest extends MagentoTestCase
{
    protected ?SharedSynonymRepositoryInterface $repository = null;
    protected ?SynonymFactory $factory = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->objects->get(SharedSynonymRepositoryInterface::class);
        $this->factory = $this->objects->get(SynonymFactory::class);
        $this->deleteTestSynonyms();
    }

    protected function tearDown(): void
    {
        if (isset($this->repository)) {
            $this->deleteTestSynonyms();
        }
        parent::tearDown();
    }

    public function test_scope_decides_which_store_views_get_a_stored_synonym(): void
    {
        $websiteId = (int) $this->objects->get(StoreRepositoryInterface::class)->getById($this->storeId)->getWebsiteId();
        $this->create('test_default', [SharedSynonymInterface::SCOPE_DEFAULT => [0]]);
        $this->create('test_website', [SharedSynonymInterface::SCOPE_WEBSITES => [$websiteId]]);
        $this->create('test_store', [SharedSynonymInterface::SCOPE_STORES => [$this->storeId]]);
        $this->create('test_elsewhere', [
            SharedSynonymInterface::SCOPE_WEBSITES => [$websiteId + 1000],
            SharedSynonymInterface::SCOPE_STORES => [$this->storeId + 1000],
        ]);

        self::assertSame(
            ['test_default', 'test_website', 'test_store'],
            $this->testIds($this->repository->getByStore($this->storeId)),
        );

        $stored = $this->repository->getByTypesenseId('test_elsewhere');
        self::assertSame(
            ['websites' => [$websiteId + 1000], 'stores' => [$this->storeId + 1000]],
            $stored->getScopes(),
        );
        self::assertSame(['product'], $stored->getEntityTypes());

        $this->repository->save($stored->setScopes([SharedSynonymInterface::SCOPE_STORES => [$this->storeId]]));
        self::assertSame(
            ['stores' => [$this->storeId]],
            $this->repository->getById((int) $stored->getId())->getScopes(),
        );
    }

    public function test_a_shared_synonym_reaches_typesense_on_publish_and_rebuild_and_leaves_with_its_scope(): void
    {
        $this->indexer->reindexStore('product', $this->storeId);
        $synonym = $this->create('test_live', [SharedSynonymInterface::SCOPE_STORES => [$this->storeId]]);
        $publisher = $this->objects->get(SharedSynonymPublisher::class);

        self::assertSame([], $publisher->publish($synonym));
        self::assertContains('test_live', $this->remoteIds());

        $this->indexer->reindexStore('product', $this->storeId);
        self::assertContains('test_live', $this->remoteIds());

        $previousTargets = $this->objects->get(SynonymTargetResolver::class)->resolve($synonym);
        self::assertCount(1, $previousTargets);
        $synonym->setScopes([SharedSynonymInterface::SCOPE_STORES => [$this->storeId + 1000]]);
        $this->repository->save($synonym);
        self::assertSame([], $publisher->publish($synonym, $previousTargets));
        self::assertNotContains('test_live', $this->remoteIds());
    }

    public function test_merge_moves_a_collection_synonym_to_the_shared_ones(): void
    {
        $this->indexer->reindexStore('product', $this->storeId);
        $collectionSynonyms = $this->objects->get(SynonymRepositoryInterface::class);
        $collectionSynonyms->save(
            $this->factory->create()
                ->setCollectionName($this->alias)
                ->setTypesenseId('test_merge')
                ->setType(SynonymInterface::TYPE_MULTI)
                ->setSynonyms(['testone', 'testtwo']),
        );

        $this->objects->get(CollectionSynonymMerger::class)->merge(false);

        self::assertSame([], $collectionSynonyms->getByCollection($this->alias));
        self::assertSame(
            [SharedSynonymInterface::SCOPE_DEFAULT => [0]],
            $this->repository->getByTypesenseId('test_merge')->getScopes(),
        );
        self::assertContains('test_merge', $this->remoteIds());
    }

    /**
     * @param array<string, int[]> $scopes
     */
    private function create(string $typesenseId, array $scopes): SharedSynonymInterface
    {
        return $this->repository->save(
            $this->factory->create()
                ->setTypesenseId($typesenseId)
                ->setType(SynonymInterface::TYPE_MULTI)
                ->setSynonyms(['testone', 'testtwo'])
                ->setEntityTypes(['product'])
                ->setScopes($scopes),
        );
    }

    /**
     * @return list<string>
     */
    private function remoteIds(): array
    {
        return array_column($this->client->collections[$this->alias]->synonyms->retrieve()['synonyms'], 'id');
    }

    /**
     * @param SharedSynonymInterface[] $synonyms
     * @return list<string>
     */
    private function testIds(array $synonyms): array
    {
        $ids = array_map(static fn (SharedSynonymInterface $synonym): string => $synonym->getTypesenseId(), $synonyms);

        return array_values(array_filter($ids, static fn (string $id): bool => str_starts_with($id, 'test_')));
    }

    private function deleteTestSynonyms(): void
    {
        $synonyms = $this->repository->getList();
        foreach ($synonyms as $synonym) {
            if (str_starts_with($synonym->getTypesenseId(), 'test_')) {
                $this->repository->delete($synonym);
            }
        }
    }
}
