<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use Typesense\Exceptions\TypesenseClientError;

/**
 * Brings the live collections in line with a stored shared synonym. A synonym that a collection has of its own
 * under the same Typesense ID takes precedence there.
 */
class SharedSynonymPublisher
{
    public function __construct(
        private readonly SynonymTargetResolver $targetResolver,
        private readonly SynonymRepositoryInterface $collectionSynonyms,
        private readonly SharedSynonymRepositoryInterface $sharedSynonyms,
        private readonly SynonymPusher $pusher,
        private readonly TypeSenseConfigInterface $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<SynonymTarget> $formerTargets collections that can have the synonym and lose it if out of scope
     * @return array<string, string> error message by alias
     */
    public function publish(SharedSynonymInterface $synonym, array $formerTargets = []): array
    {
        $typesenseId = $synonym->getTypesenseId();
        $targets = $this->targetResolver->resolve($synonym);
        $aliases = array_map(static fn (SynonymTarget $target): string => $target->alias, $targets);
        $left = array_values(array_filter(
            $formerTargets,
            static fn (SynonymTarget $target): bool => !in_array($target->alias, $aliases, true),
        ));

        $failures = $this->forEachTarget($targets, $typesenseId, function (SynonymTarget $target) use ($synonym): void {
            $own = $this->getOwnSynonym($target, $synonym->getTypesenseId());
            $this->pusher->push($own ?? $synonym, $target->alias, $target->storeId);
        });

        return $failures + $this->withdraw($typesenseId, $left);
    }

    /**
     * @return list<string> aliases in scope whose own synonym with the same Typesense ID applies instead
     */
    public function getOverridingAliases(SharedSynonymInterface $synonym): array
    {
        $overriding = [];
        $targets = $this->targetResolver->resolve($synonym);
        foreach ($targets as $target) {
            if ($this->getOwnSynonym($target, $synonym->getTypesenseId()) !== null) {
                $overriding[] = $target->alias;
            }
        }

        return $overriding;
    }

    /**
     * Removes a shared synonym from the collections.
     *
     * @param list<SynonymTarget> $targets
     * @return array<string, string> error message by alias
     */
    public function withdraw(string $typesenseId, array $targets): array
    {
        return $this->forEachTarget($targets, $typesenseId, function (SynonymTarget $target) use ($typesenseId): void {
            $this->replace($target, $typesenseId, $this->getOwnSynonym($target, $typesenseId));
        });
    }

    /**
     * Gives the ID back to the synonym that is stored for it: the collection's own one or a shared one in scope.
     * Without either, the ID leaves the collections.
     *
     * @param list<SynonymTarget> $targets
     * @return array<string, string> error message by alias
     */
    public function restore(string $typesenseId, array $targets): array
    {
        $shared = $this->getSharedSynonym($typesenseId);
        $sharedAliases = $shared === null ? [] : array_map(
            static fn (SynonymTarget $target): string => $target->alias,
            $this->targetResolver->resolve($shared),
        );

        return $this->forEachTarget(
            $targets,
            $typesenseId,
            function (SynonymTarget $target) use ($typesenseId, $shared, $sharedAliases): void {
                $stored = $this->getOwnSynonym($target, $typesenseId)
                    ?? (in_array($target->alias, $sharedAliases, true) ? $shared : null);
                $this->replace($target, $typesenseId, $stored);
            },
        );
    }

    private function replace(SynonymTarget $target, string $typesenseId, ?SynonymInterface $synonym): void
    {
        if ($synonym === null) {
            $this->pusher->delete($typesenseId, $target->alias, $target->storeId);

            return;
        }

        $this->pusher->push($synonym, $target->alias, $target->storeId);
    }

    /**
     * @param list<SynonymTarget> $targets
     * @param callable(SynonymTarget): void $action
     * @return array<string, string>
     */
    private function forEachTarget(array $targets, string $typesenseId, callable $action): array
    {
        $failures = [];
        $unreachable = [];
        foreach ($targets as $target) {
            $server = $this->config->getHost($target->storeId) . ':' . $this->config->getPort($target->storeId);
            if (isset($unreachable[$server])) {
                $failures[$target->alias] = $unreachable[$server];
                continue;
            }

            try {
                $action($target);
            } catch (\Throwable $e) {
                $failures[$target->alias] = $e->getMessage();
                // Without an answer every further request would wait for the full timeout too.
                if (!$e instanceof TypesenseClientError) {
                    $unreachable[$server] = $e->getMessage();
                }
                $this->logger->error(sprintf(
                    'Failed to update synonym %s in collection %s: %s',
                    $typesenseId,
                    $target->alias,
                    $e->getMessage(),
                ));
            }
        }

        return $failures;
    }

    private function getOwnSynonym(SynonymTarget $target, string $typesenseId): ?SynonymInterface
    {
        try {
            return $this->collectionSynonyms->getByTypesenseId($target->alias, $typesenseId);
        } catch (NoSuchEntityException) {
            return null;
        }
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
