<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\SelfMaintainedEntityInterface;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;

class SynonymTargetResolver
{
    public function __construct(
        private readonly EntityIndexerPool $indexerPool,
        private readonly IndexableStoreResolver $storeResolver,
        private readonly CollectionNameResolverInterface $nameResolver,
    ) {
    }

    /**
     * Entity types whose collections a rebuild creates. Self-maintained ones never get their synonyms reapplied.
     *
     * @return list<string>
     */
    public function getEntityTypes(): array
    {
        $indexers = array_filter(
            $this->indexerPool->getAll(),
            static fn (object $indexer): bool => !$indexer instanceof SelfMaintainedEntityInterface,
        );

        return array_keys($indexers);
    }

    /**
     * @return list<SynonymTarget> one per entity type and store view that is indexed
     */
    public function getAll(): array
    {
        return $this->getTargets($this->getEntityTypes());
    }

    /**
     * @return list<SynonymTarget>
     */
    public function resolve(SharedSynonymInterface $synonym): array
    {
        $scopes = $synonym->getScopes();
        $targets = $this->getTargets(array_values(array_intersect($this->getEntityTypes(), $synonym->getEntityTypes())));

        return array_values(array_filter(
            $targets,
            static fn (SynonymTarget $target): bool => isset($scopes[SharedSynonymInterface::SCOPE_DEFAULT])
                || in_array($target->websiteId, $scopes[SharedSynonymInterface::SCOPE_WEBSITES] ?? [], true)
                || in_array($target->storeId, $scopes[SharedSynonymInterface::SCOPE_STORES] ?? [], true),
        ));
    }

    /**
     * @param array<string, string> $failures error message by alias
     * @return array<string, string> only those of collections in the synonym's scope
     */
    public function filterInScope(SharedSynonymInterface $synonym, array $failures): array
    {
        $targets = $this->resolve($synonym);
        $aliases = array_map(static fn (SynonymTarget $target): string => $target->alias, $targets);

        return array_intersect_key($failures, array_flip($aliases));
    }

    /**
     * @param list<string> $entityTypes
     * @return list<SynonymTarget>
     */
    private function getTargets(array $entityTypes): array
    {
        $targets = [];
        foreach ($entityTypes as $entityType) {
            $stores = $this->storeResolver->getStores($entityType);
            foreach ($stores as $store) {
                $storeId = (int) $store->getId();
                $targets[] = new SynonymTarget(
                    $entityType,
                    $storeId,
                    (int) $store->getWebsiteId(),
                    $this->nameResolver->resolve($entityType, (string) $store->getCode(), $storeId),
                );
            }
        }

        return $targets;
    }
}
