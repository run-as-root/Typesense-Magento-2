<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

use Magento\Framework\Exception\NoSuchEntityException;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\ResourceModel\Synonym as SynonymResource;

/**
 * Turns equal synonyms of single collections into one shared synonym that covers the same collections.
 */
class CollectionSynonymMerger
{
    private const IMPORT_ID_PREFIX = 'es-thesaurus-';

    public function __construct(
        private readonly SynonymTargetResolver $targetResolver,
        private readonly SynonymRepositoryInterface $collectionSynonyms,
        private readonly SharedSynonymRepositoryInterface $sharedSynonyms,
        private readonly SynonymFactory $synonymFactory,
        private readonly SharedSynonymPublisher $publisher,
        private readonly SynonymResource $resource,
    ) {
    }

    /**
     * @return array{
     *     merged: list<array{synonym: SharedSynonymInterface, count: int, failures: array<string, string>}>,
     *     covered: int,
     *     skipped: list<string>,
     * } covered counts the ones an existing shared synonym makes redundant, skipped are the Typesense IDs that
     *   an existing shared synonym uses for something else
     */
    public function merge(bool $dryRun): array
    {
        $targets = $this->targetResolver->getAll();
        $covered = [];
        $skipped = [];
        $usedIds = [];
        $merges = [];

        $groups = $this->getGroups($targets, $covered, $skipped);
        foreach ($groups as $group) {
            $parts = $this->split($group, $targets);
            foreach ($parts as $part) {
                $synonym = $this->createShared($part, $targets, $usedIds);
                // The unique key in the database ignores case.
                $usedIds[] = strtolower($synonym->getTypesenseId());
                $merges[] = ['part' => $part, 'synonym' => $synonym];
            }
        }

        if (!$dryRun) {
            // All are stored before any is published: a former ID can belong to another merged synonym now.
            $this->store($merges, $covered);
        }

        // New IDs replace nothing. Pushing them first keeps the words live when a former ID gets other words.
        usort($merges, fn (array $a, array $b): int => $this->hasNewId($b) <=> $this->hasNewId($a));

        $merged = [];
        foreach ($merges as $merge) {
            $merged[] = [
                'synonym' => $merge['synonym'],
                'count' => count($merge['part']),
                'failures' => $dryRun ? [] : $this->publish($merge['part'], $merge['synonym']),
            ];
        }

        return ['merged' => $merged, 'covered' => count($covered), 'skipped' => $skipped];
    }

    /**
     * @param list<SynonymTarget> $targets
     * @param list<SynonymInterface> $covered
     * @param list<string> $skipped
     * @return list<list<array{synonym: SynonymInterface, target: SynonymTarget}>> grouped by type, root and words
     */
    private function getGroups(array $targets, array &$covered, array &$skipped): array
    {
        $groups = [];
        foreach ($targets as $target) {
            $synonyms = $this->collectionSynonyms->getByCollection($target->alias);
            foreach ($synonyms as $synonym) {
                $typesenseId = $synonym->getTypesenseId();
                $shared = $this->getSharedSynonym($typesenseId);
                if ($shared !== null && $this->covers($shared, $synonym, $target)) {
                    $covered[] = $synonym;
                    continue;
                }
                if ($shared !== null) {
                    $skipped[] = $typesenseId;
                    continue;
                }

                // The ElasticSuite import finds its synonyms by ID, so they only merge among themselves.
                $importId = str_starts_with($typesenseId, self::IMPORT_ID_PREFIX) ? $typesenseId : '';
                $groups[$importId . $this->getContent($synonym)][] = ['synonym' => $synonym, 'target' => $target];
            }
        }
        $skipped = array_values(array_unique($skipped));

        return array_values($groups);
    }

    /**
     * One shared synonym applies to the same store views for each of its entity types. Where the store views
     * differ, each entity type gets its own.
     *
     * @param list<array{synonym: SynonymInterface, target: SynonymTarget}> $group
     * @param list<SynonymTarget> $targets
     * @return list<list<array{synonym: SynonymInterface, target: SynonymTarget}>>
     */
    private function split(array $group, array $targets): array
    {
        $aliases = $this->getAliases(array_column($group, 'target'));
        $candidate = $this->synonymFactory->create()
            ->setEntityTypes($this->getEntityTypes($group))
            ->setScopes($this->getScopes($group, $targets));
        if ($this->getAliases($this->targetResolver->resolve($candidate)) === $aliases) {
            return [$group];
        }

        $parts = [];
        foreach ($group as $item) {
            $parts[$item['target']->entityType][] = $item;
        }

        return array_values($parts);
    }

    /**
     * @param list<array{synonym: SynonymInterface, target: SynonymTarget}> $part
     * @param list<SynonymTarget> $targets
     * @param list<string> $usedIds
     */
    private function createShared(array $part, array $targets, array $usedIds): SharedSynonymInterface
    {
        $source = $part[0]['synonym'];
        $typesenseId = $source->getTypesenseId();
        if (in_array(strtolower($typesenseId), $usedIds, true)) {
            $typesenseId = 'syn_' . bin2hex(random_bytes(6));
        }

        return $this->synonymFactory->create()
            ->setTypesenseId($typesenseId)
            ->setType($source->getType())
            ->setRoot($source->getRoot())
            ->setSynonyms($source->getSynonyms())
            ->setEntityTypes($this->getEntityTypes($part))
            ->setScopes($this->getScopes($part, $targets));
    }

    /**
     * @param list<array{part: list<array{synonym: SynonymInterface, target: SynonymTarget}>, synonym: SharedSynonymInterface}> $merges
     * @param list<SynonymInterface> $covered
     */
    private function store(array $merges, array $covered): void
    {
        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($covered as $synonym) {
                $this->collectionSynonyms->delete($synonym);
            }
            foreach ($merges as $merge) {
                foreach ($merge['part'] as $item) {
                    $this->collectionSynonyms->delete($item['synonym']);
                }
                $this->sharedSynonyms->save($merge['synonym']);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    /**
     * @param list<array{synonym: SynonymInterface, target: SynonymTarget}> $part
     * @return array<string, string> error message by alias
     */
    private function publish(array $part, SharedSynonymInterface $shared): array
    {
        $failures = $this->publisher->publish($shared);
        foreach ($part as $item) {
            $formerId = $item['synonym']->getTypesenseId();
            // A collection that did not get the shared synonym keeps the former one until the next rebuild.
            if ($formerId !== $shared->getTypesenseId() && !isset($failures[$item['target']->alias])) {
                $failures += $this->publisher->restore($formerId, [$item['target']]);
            }
        }

        return $failures;
    }

    /**
     * A website or the whole installation stands for its store views when the synonym is in every indexed one.
     *
     * @param list<array{synonym: SynonymInterface, target: SynonymTarget}> $items
     * @param list<SynonymTarget> $targets
     * @return array<string, int[]>
     */
    private function getScopes(array $items, array $targets): array
    {
        $entityTypes = $this->getEntityTypes($items);
        $covered = [];
        foreach ($items as $item) {
            $covered[$item['target']->websiteId][$item['target']->storeId] = true;
        }
        $indexed = [];
        foreach ($targets as $target) {
            if (in_array($target->entityType, $entityTypes, true)) {
                $indexed[$target->websiteId][$target->storeId] = true;
            }
        }

        $websiteIds = [];
        $storeIds = [];
        foreach ($covered as $websiteId => $stores) {
            if (count($stores) === count($indexed[$websiteId])) {
                $websiteIds[] = $websiteId;
                continue;
            }
            $storeIds = array_merge($storeIds, array_keys($stores));
        }

        if (count($websiteIds) === count($indexed)) {
            return [SharedSynonymInterface::SCOPE_DEFAULT => [0]];
        }

        return [
            SharedSynonymInterface::SCOPE_WEBSITES => $websiteIds,
            SharedSynonymInterface::SCOPE_STORES => $storeIds,
        ];
    }

    /**
     * @param list<array{synonym: SynonymInterface, target: SynonymTarget}> $items
     * @return list<string>
     */
    private function getEntityTypes(array $items): array
    {
        $entityTypes = array_map(static fn (array $item): string => $item['target']->entityType, $items);

        return array_values(array_unique($entityTypes));
    }

    /**
     * @param list<SynonymTarget> $targets
     * @return list<string>
     */
    private function getAliases(array $targets): array
    {
        $aliases = array_unique(array_map(static fn (SynonymTarget $target): string => $target->alias, $targets));
        sort($aliases);

        return $aliases;
    }

    /**
     * @param array{part: list<array{synonym: SynonymInterface, target: SynonymTarget}>, synonym: SharedSynonymInterface} $merge
     */
    private function hasNewId(array $merge): bool
    {
        return $merge['synonym']->getTypesenseId() !== $merge['part'][0]['synonym']->getTypesenseId();
    }

    private function covers(SharedSynonymInterface $shared, SynonymInterface $synonym, SynonymTarget $target): bool
    {
        return $shared->getTypesenseId() === $synonym->getTypesenseId()
            && $this->getContent($shared) === $this->getContent($synonym)
            && in_array($target->alias, $this->getAliases($this->targetResolver->resolve($shared)), true);
    }

    private function getContent(SynonymInterface $synonym): string
    {
        $words = $synonym->getSynonyms();
        sort($words);

        return json_encode([$synonym->getType(), $synonym->getRoot(), $words], JSON_THROW_ON_ERROR);
    }

    private function getSharedSynonym(string $typesenseId): ?SharedSynonymInterface
    {
        try {
            return $this->sharedSynonyms->getByTypesenseId($typesenseId);
        } catch (NoSuchEntityException) {
            return null;
        }
    }
}
