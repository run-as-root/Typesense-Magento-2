<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\ElasticSuite;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;

/**
 * ElasticSuite applies its thesaurus to every full-text container, product search and the category autocomplete
 * alike, so each group of terms becomes one shared synonym for products and categories. It keeps the thesaurus'
 * scope: all store views, or the assigned ones.
 */
class SynonymImporter
{
    private const array ENTITY_TYPES = ['product', 'category'];

    public function __construct(
        private readonly ElasticSuiteReader $reader,
        private readonly ThesaurusMapper $mapper,
        private readonly StoreScope $storeScope,
        private readonly SharedSynonymRepositoryInterface $repository,
        private readonly SynonymRepositoryInterface $collectionSynonyms,
        private readonly SynonymFactory $synonymFactory,
        private readonly SynonymTargetResolver $targetResolver,
        private readonly SharedSynonymPublisher $publisher,
    ) {
    }

    public function import(ImportReport $report, bool $dryRun, ?string $storeCode): void
    {
        if (!$this->reader->hasTables(
            ElasticSuiteReader::THESAURUS,
            ElasticSuiteReader::THESAURUS_STORE,
            ElasticSuiteReader::THESAURUS_EXPANDED_TERMS,
        )) {
            $report->note(ImportReport::SYNONYMS, 'ElasticSuite thesaurus tables not found, nothing to import');

            return;
        }

        $mapped = $this->mapper->map(
            $this->reader->getThesauri(),
            $this->reader->getThesaurusStoreIds(),
            $this->reader->getExpandedTerms(),
            $this->reader->getReferenceTerms(),
        );
        foreach ($mapped['skipped'] as $skip) {
            $report->skipped(ImportReport::SYNONYMS, $skip['subject'], $skip['reason']);
        }

        $stores = $this->storeScope->getStores($storeCode);
        foreach ($mapped['definitions'] as $definition) {
            $targets = $this->filterStores($stores, $definition['store_ids']);
            if ($targets === []) {
                $report->skipped(
                    ImportReport::SYNONYMS,
                    $definition['label'],
                    sprintf('store view(s) %s not in scope', implode(', ', $definition['store_ids'])),
                );
                continue;
            }

            $allStores = $storeCode === null && in_array(0, $definition['store_ids'], true);
            $this->upsert($definition, $allStores ? null : $targets, $report, $dryRun);
        }
    }

    /**
     * @param list<Store> $stores
     * @param list<int> $storeIds 0 meaning all store views
     * @return list<Store>
     */
    private function filterStores(array $stores, array $storeIds): array
    {
        if (in_array(0, $storeIds, true)) {
            return $stores;
        }

        return array_values(array_filter(
            $stores,
            static fn (Store $store): bool => in_array((int) $store->getId(), $storeIds, true),
        ));
    }

    /**
     * @param array{typesense_id: string, type: string, root: string|null, synonyms: list<string>} $definition
     * @param list<Store>|null $stores null meaning all store views
     */
    private function upsert(array $definition, ?array $stores, ImportReport $report, bool $dryRun): void
    {
        try {
            $synonym = $this->repository->getByTypesenseId($definition['typesense_id']);
            $isNew = false;
        } catch (NoSuchEntityException) {
            $synonym = $this->synonymFactory->create()
                ->setTypesenseId($definition['typesense_id'])
                ->setEntityTypes([])
                ->setScopes([]);
            $isNew = true;
        }

        $previousScopes = $synonym->getScopes();
        $previousEntityTypes = $synonym->getEntityTypes();
        $isSameContent = $synonym->getType() === $definition['type']
            && $synonym->getRoot() === $definition['root']
            && $synonym->getSynonyms() === $definition['synonyms'];
        $synonym->setScopes($this->extendScopes($previousScopes, $stores));
        $synonym->setEntityTypes(array_values(array_unique([...$previousEntityTypes, ...self::ENTITY_TYPES])));
        $isUnchanged = !$isNew
            && $isSameContent
            && $synonym->getScopes() === $previousScopes
            && $synonym->getEntityTypes() === $previousEntityTypes;

        if ($isNew) {
            $report->created(ImportReport::SYNONYMS);
        } elseif ($isUnchanged) {
            $report->unchanged(ImportReport::SYNONYMS);
        } else {
            $report->updated(ImportReport::SYNONYMS);
        }

        if ($dryRun) {
            return;
        }

        if (!$isUnchanged) {
            $synonym->setType($definition['type'])
                ->setRoot($definition['root'])
                ->setSynonyms($definition['synonyms']);
            $this->repository->save($synonym);
        }
        $this->deleteCollectionSynonyms($synonym);

        // Published even when unchanged, so a synonym whose earlier push failed reaches Typesense.
        $failures = $this->publisher->publish($synonym);
        foreach ($failures as $alias => $message) {
            $report->note(ImportReport::SYNONYMS, sprintf(
                '%s saved for %s but not pushed (%s); run the import again',
                $definition['typesense_id'],
                $alias,
                $message,
            ));
        }
    }

    /**
     * Only adds: the scope can have been widened in the Admin, or by an earlier run for another store view.
     *
     * @param array<string, int[]> $scopes
     * @param list<Store>|null $stores null meaning all store views
     * @return array<string, int[]>
     */
    private function extendScopes(array $scopes, ?array $stores): array
    {
        if ($stores === null) {
            return [SharedSynonymInterface::SCOPE_DEFAULT => [0]];
        }

        foreach ($stores as $store) {
            $websiteIds = $scopes[SharedSynonymInterface::SCOPE_WEBSITES] ?? [];
            if (!in_array((int) $store->getWebsiteId(), $websiteIds, true)) {
                $scopes[SharedSynonymInterface::SCOPE_STORES][] = (int) $store->getId();
            }
        }

        return $scopes;
    }

    /**
     * Before 1.6.0 the import wrote one synonym per collection. Those would take precedence over the shared one.
     */
    private function deleteCollectionSynonyms(SharedSynonymInterface $synonym): void
    {
        $targets = $this->targetResolver->resolve($synonym);
        foreach ($targets as $target) {
            try {
                $this->collectionSynonyms->delete(
                    $this->collectionSynonyms->getByTypesenseId($target->alias, $synonym->getTypesenseId()),
                );
            } catch (NoSuchEntityException) {
                continue;
            }
        }
    }
}
