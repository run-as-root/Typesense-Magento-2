<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\ResourceModel\Synonym as SynonymResource;
use RunAsRoot\TypeSense\Model\ResourceModel\Synonym\Collection;
use RunAsRoot\TypeSense\Model\ResourceModel\Synonym\CollectionFactory;

/**
 * Shared synonyms live in the table of the collection synonyms, with an empty collection.
 */
class SharedSynonymRepository implements SharedSynonymRepositoryInterface
{
    private const NO_COLLECTION = '';

    public function __construct(
        private readonly SynonymResource $resource,
        private readonly CollectionFactory $collectionFactory,
        private readonly StoreRepositoryInterface $storeRepository,
    ) {
    }

    public function save(SharedSynonymInterface $synonym): SharedSynonymInterface
    {
        $synonym->setCollectionName(self::NO_COLLECTION);

        try {
            $this->resource->save($synonym);
        } catch (\Exception $e) {
            throw new CouldNotSaveException(__('Could not save synonym: %1', $e->getMessage()), $e);
        }

        return $synonym;
    }

    public function delete(SharedSynonymInterface $synonym): void
    {
        try {
            $this->resource->delete($synonym);
        } catch (\Exception $e) {
            throw new CouldNotDeleteException(__('Could not delete synonym: %1', $e->getMessage()), $e);
        }
    }

    public function getById(int $id): SharedSynonymInterface
    {
        $collection = $this->createCollection();
        $collection->addFieldToFilter('synonym_id', (string) $id);

        return $this->load($collection)[0]
            ?? throw new NoSuchEntityException(__('Shared synonym with ID "%1" does not exist.', $id));
    }

    public function getByTypesenseId(string $typesenseId): SharedSynonymInterface
    {
        $collection = $this->createCollection();
        $collection->addFieldToFilter('typesense_id', $typesenseId);

        return $this->load($collection)[0]
            ?? throw new NoSuchEntityException(__('Shared synonym "%1" does not exist.', $typesenseId));
    }

    public function getList(): array
    {
        return $this->load($this->createCollection());
    }

    public function getByStore(int $storeId): array
    {
        $websiteId = (int) $this->storeRepository->getById($storeId)->getWebsiteId();
        $ids = $this->resource->getIdsByStore($storeId, $websiteId);
        if ($ids === []) {
            return [];
        }

        $collection = $this->createCollection();
        $collection->addFieldToFilter('synonym_id', ['in' => $ids]);

        return $this->load($collection);
    }

    private function createCollection(): Collection
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('collection', self::NO_COLLECTION);
        $collection->setOrder('synonym_id', 'ASC');

        return $collection;
    }

    /**
     * @return list<SharedSynonymInterface>
     */
    private function load(Collection $collection): array
    {
        /** @var list<SharedSynonymInterface> $synonyms */
        $synonyms = array_values($collection->getItems());
        $ids = array_map(static fn (SharedSynonymInterface $synonym): int => (int) $synonym->getId(), $synonyms);
        $scopes = $this->resource->getScopes($ids);
        foreach ($synonyms as $synonym) {
            $synonym->setScopes($scopes[(int) $synonym->getId()] ?? []);
        }

        return $synonyms;
    }
}
