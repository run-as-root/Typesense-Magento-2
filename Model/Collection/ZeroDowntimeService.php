<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Collection;

use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\AliasManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\PostSwapApplierInterface;
use RunAsRoot\TypeSense\Model\Indexer\SchemaChangeHandler;
use Typesense\Exceptions\ObjectNotFound;

class ZeroDowntimeService
{
    /**
     * @param array<string, PostSwapApplierInterface> $appliers
     */
    public function __construct(
        private readonly CollectionManagerInterface $collectionManager,
        private readonly AliasManagerInterface $aliasManager,
        private readonly CollectionNameResolverInterface $nameResolver,
        private readonly LoggerInterface $logger,
        private readonly FlagManager $flags,
        private readonly SchemaChangeHandler $schemaChangeHandler,
        private readonly LockManagerInterface $lockManager,
        private readonly array $appliers = [],
    ) {
    }

    public function startReindex(string $entityType, string $storeCode, array $schema, ?int $storeId = null): string
    {
        $aliasName = $this->nameResolver->resolve($entityType, $storeCode, $storeId);
        $version = $this->getNextVersion($aliasName, $storeId);
        $collectionName = $this->nameResolver->resolveVersioned($entityType, $storeCode, $version, $storeId);

        $schema['name'] = $collectionName;
        $this->collectionManager->createCollection($collectionName, $schema, $storeId);

        $this->logger->info("Created versioned collection: {$collectionName}");

        return $collectionName;
    }

    /**
     * @return bool whether the new collection's schema differs from the one that was live (true for a first build)
     * @throws ApplierFailedException when the collection state could not be re-created on a collection that
     *     would replace a live one; the alias keeps pointing at the live collection
     */
    public function finishReindex(string $entityType, string $storeCode, string $collectionName, ?int $storeId = null): bool
    {
        $aliasName = $this->nameResolver->resolve($entityType, $storeCode, $storeId);

        // Read before the swap: the version that was live is the only safe rollback target. The
        // highest lower number may be a half-built orphan or the version rolled away from.
        $previouslyLive = $this->getAliasTarget($aliasName, $storeId);
        // A plain collection squatting on the alias name blocks alias creation (pre-versioning installs).
        $plainLive = $previouslyLive === null
            && $this->collectionManager->collectionExists($aliasName, $storeId)
            && !$this->aliasManager->aliasExists($aliasName, $storeId);

        // Synonyms and overrides live on the collection, so the new one must carry them before it goes live.
        $this->runAppliers($entityType, $storeCode, $collectionName, $storeId, $previouslyLive !== null || $plainLive);

        if ($plainLive) {
            $this->collectionManager->deleteCollection($aliasName, $storeId);
            $this->logger->info("One-time migration: deleted plain collection {$aliasName} to make way for the alias");
        }

        $schemaChanged = $previouslyLive === null || $this->schemaDiffers($previouslyLive, $collectionName, $storeId);

        $this->aliasManager->upsertAlias($aliasName, $collectionName, $storeId);
        $this->logger->info("Swapped alias {$aliasName} → {$collectionName}");

        $this->recordSwap($aliasName, $collectionName, $previouslyLive);
        // The new schema is already live. Housekeeping must never suppress cache invalidation.
        try {
            $this->cleanupOldVersions($aliasName, $collectionName, $previouslyLive, $storeId);
        } catch (\Throwable $e) {
            $this->logger->warning("Could not clean old collections for {$aliasName}", ['exception' => $e]);
        }

        return $schemaChanged;
    }

    // Cached category pages also sort by concrete fields created by a schema pattern.
    private function schemaDiffers(string $previousCollection, string $newCollection, ?int $storeId): bool
    {
        try {
            $previous = $this->collectionManager->getCollection($previousCollection, $storeId);
            $new = $this->collectionManager->getCollection($newCollection, $storeId);
        } catch (\Throwable $e) {
            $this->logger->warning(
                "Could not compare the schemas of {$previousCollection} and {$newCollection}: {$e->getMessage()}",
                ['exception' => $e],
            );

            return true;
        }

        return $this->fieldSignature($previous) !== $this->fieldSignature($new);
    }

    /**
     * @param array<string, mixed> $collection
     * @return array<string, array<string, mixed>> field name => normalized definition
     */
    private function fieldSignature(array $collection): array
    {
        $signature = [];
        $fields = is_array($collection['fields'] ?? null) ? $collection['fields'] : [];
        foreach ($fields as $field) {
            $name = (string) ($field['name'] ?? '');
            ksort($field);
            $signature[$name] = $field;
        }
        ksort($signature);

        return $signature;
    }

    private function runAppliers(
        string $entityType,
        string $storeCode,
        string $collectionName,
        ?int $storeId,
        bool $replacesLiveCollection,
    ): void {
        if ($storeId === null) {
            $this->logger->info(
                "No store id for {$entityType}/{$storeCode}: skipping post-swap appliers on {$collectionName}",
            );
            return;
        }

        $failures = [];
        $firstFailure = null;
        foreach ($this->appliers as $code => $applier) {
            try {
                $applier->apply($entityType, $storeId, $storeCode, $collectionName);
            } catch (\Throwable $e) {
                $this->logger->error(
                    "Post-swap applier {$code} failed on {$collectionName}: {$e->getMessage()}",
                    ['exception' => $e],
                );
                $failures[] = "{$code}: {$e->getMessage()}";
                $firstFailure ??= $e;
            }
        }

        // A first build has nothing live to protect: serving it without synonyms beats serving no search at all.
        if ($failures === [] || !$replacesLiveCollection) {
            return;
        }

        throw new ApplierFailedException(
            sprintf(
                'Could not re-create the collection state on %s (%s); the previous collection stays live',
                $collectionName,
                implode('; ', $failures),
            ),
            0,
            $firstFailure,
        );
    }

    public function rollback(string $entityType, string $storeCode, ?int $storeId = null): string
    {
        $aliasName = $this->nameResolver->resolve($entityType, $storeCode, $storeId);
        $lockName = "typesense_reindex_{$entityType}_{$storeId}";
        if (!$this->lockManager->lock($lockName, 0)) {
            throw new \RuntimeException("Cannot roll back {$aliasName} while indexing");
        }

        try {
            $current = $this->getAliasTarget($aliasName, $storeId);
            $history = $this->flags->getFlagData($this->historyKey($aliasName));
            $previous = is_array($history) ? ($history['previous'] ?? null) : null;
            if ($current === null || !is_string($previous) || ($history['current'] ?? null) !== $current
                || $previous === $current || $this->parseVersion($aliasName, $previous) === null
                || !$this->collectionManager->collectionExists($previous, $storeId)
            ) {
                throw new \RuntimeException('No previous version to roll back to');
            }

            $this->aliasManager->upsertAlias($aliasName, $previous, $storeId);
            $this->recordSwap($aliasName, $previous, $current);
            $this->schemaChangeHandler->handle([$aliasName]);
            $this->logger->info("Rolled back alias {$aliasName} → {$previous}");

            return $previous;
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    private function historyKey(string $alias): string
    {
        return 'typesense_swap_' . hash('sha256', $alias);
    }

    private function recordSwap(string $alias, string $current, ?string $previous): void
    {
        // Only a successful alias write establishes a rollback target. Version numbers can belong to
        // interrupted builds. An absent or stale history entry disables rollback until the next swap.
        try {
            $this->flags->saveFlag($this->historyKey($alias), ['current' => $current, 'previous' => $previous]);
        } catch (\Throwable $e) {
            $this->logger->error("Could not record rollback target for {$alias}", ['exception' => $e]);
        }
    }

    private function getNextVersion(string $aliasName, ?int $storeId): int
    {
        $target = $this->getAliasTarget($aliasName, $storeId);
        $highest = $target === null ? 0 : ($this->parseVersion($aliasName, $target) ?? 0);

        // After a rollback the alias is behind the newest collection; reusing its number would collide.
        $existing = array_keys($this->listVersions($aliasName, $storeId));

        return max([$highest, ...$existing]) + 1;
    }

    private function getAliasTarget(string $aliasName, ?int $storeId = null): ?string
    {
        try {
            $alias = $this->aliasManager->getAlias($aliasName, $storeId);
        } catch (ObjectNotFound) {
            return null;
        }

        return $alias['collection_name'] ?? null;
    }

    private function cleanupOldVersions(
        string $aliasName,
        string $currentCollection,
        ?string $previouslyLive,
        ?int $storeId,
    ): void {
        $versions = $this->listVersions($aliasName, $storeId);

        foreach ($versions as $name) {
            if ($name !== $currentCollection && $name !== $previouslyLive) {
                $this->collectionManager->deleteCollection($name, $storeId);
                $this->logger->info("Deleted old collection: {$name}");
            }
        }
    }

    /**
     * @return array<int, string> version number => collection name
     */
    private function listVersions(string $aliasName, ?int $storeId): array
    {
        $collections = $this->collectionManager->listCollections($storeId);
        $versions = [];
        foreach ($collections as $collection) {
            $version = $this->parseVersion($aliasName, $collection['name']);
            if ($version !== null) {
                $versions[$version] = $collection['name'];
            }
        }

        return $versions;
    }

    private function parseVersion(string $aliasName, string $collectionName): ?int
    {
        if (preg_match('/^' . preg_quote($aliasName, '/') . '_v(\d+)$/', $collectionName, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }
}
