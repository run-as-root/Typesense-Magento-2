<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Collection\Applier;

use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\PostSwapApplierInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Synonym\SynonymPusher;

class SynonymApplier implements PostSwapApplierInterface
{
    public function __construct(
        private readonly SynonymRepositoryInterface $repository,
        private readonly SynonymPusher $pusher,
        private readonly CollectionNameResolverInterface $nameResolver,
        private readonly LoggerInterface $logger,
        private readonly SharedSynonymRepositoryInterface $sharedRepository,
    ) {
    }

    public function apply(string $entityType, int $storeId, string $storeCode, string $collectionName): void
    {
        $synonyms = $this->getSynonyms($entityType, $storeId, $storeCode);

        $failure = null;
        foreach ($synonyms as $synonym) {
            try {
                $this->pusher->push($synonym, $collectionName, $storeId);
            } catch (\Throwable $e) {
                $failure ??= $e;
                $this->logger->error(sprintf(
                    'Failed to apply synonym %s to collection %s: %s',
                    $synonym->getTypesenseId(),
                    $collectionName,
                    $e->getMessage(),
                ));
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @return list<SynonymInterface> the collection's own synonym replaces a shared one with the same Typesense ID
     */
    private function getSynonyms(string $entityType, int $storeId, string $storeCode): array
    {
        $aliasName = $this->nameResolver->resolve($entityType, $storeCode, $storeId);
        $ownSynonyms = $this->repository->getByCollection($aliasName);
        $ownIds = array_map(
            static fn (SynonymInterface $synonym): string => strtolower($synonym->getTypesenseId()),
            $ownSynonyms,
        );

        $sharedSynonyms = array_filter(
            $this->sharedRepository->getByStore($storeId),
            static fn (SharedSynonymInterface $synonym): bool => in_array($entityType, $synonym->getEntityTypes(), true)
                && !in_array(strtolower($synonym->getTypesenseId()), $ownIds, true),
        );

        return array_merge(array_values($sharedSynonyms), array_values($ownSynonyms));
    }
}
