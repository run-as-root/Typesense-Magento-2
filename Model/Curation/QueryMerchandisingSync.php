<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Curation;

use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\OverrideManagerInterface;
use RunAsRoot\TypeSense\Api\QueryMerchandisingRepositoryInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;

class QueryMerchandisingSync
{
    public function __construct(
        private readonly OverrideManagerInterface $overrideManager,
        private readonly CollectionNameResolverInterface $collectionNameResolver,
        private readonly QueryMerchandisingRepositoryInterface $repository,
        private readonly LoggerInterface $logger,
        private readonly TypeSenseConfigInterface $config,
    ) {
    }

    public function sync(
        int $queryMerchandisingId,
        int $storeId,
        string $storeCode,
        ?string $targetCollection = null,
    ): void {
        $collectionName = $targetCollection
            ?? $this->collectionNameResolver->resolve('product', $storeCode, $storeId);
        $overrideId = sprintf('query_merch_%d', $queryMerchandisingId);

        try {
            $queryRule = $this->repository->getById($queryMerchandisingId);
        } catch (NoSuchEntityException) {
            $this->logger->info(sprintf(
                'Query merchandising rule %d no longer exists — deleting override %s',
                $queryMerchandisingId,
                $overrideId,
            ));
            $this->overrideManager->deleteOverride($collectionName, $overrideId, $storeId);
            return;
        }

        if (!$this->config->isQueryMerchandiserEnabled($storeId) || !$queryRule->isActive()
            || $queryRule->getStoreId() !== $storeId
        ) {
            $this->logger->info(sprintf(
                'Query merchandising rule %d is disabled for this store — deleting override %s',
                $queryMerchandisingId,
                $overrideId,
            ));
            $this->overrideManager->deleteOverride($collectionName, $overrideId, $storeId);
            return;
        }

        $payload = [
            'rule' => [
                'query' => $queryRule->getQuery(),
                'match' => $queryRule->getMatchType(),
            ],
            'includes' => $this->withStringIds($queryRule->getIncludes()),
            'excludes' => $this->withStringIds($queryRule->getExcludes()),
        ];

        $this->logger->info(sprintf(
            'Upserting override %s on collection %s for query "%s"',
            $overrideId,
            $collectionName,
            $queryRule->getQuery(),
        ));

        $this->overrideManager->createOverride($collectionName, $overrideId, $payload, $storeId);
    }

    public function remove(int $ruleId, int $storeId, string $storeCode): void
    {
        $this->overrideManager->deleteOverride(
            $this->collectionNameResolver->resolve('product', $storeCode, $storeId),
            sprintf('query_merch_%d', $ruleId),
            $storeId,
        );
    }

    /** Legacy records used numeric Magento IDs. Typesense requires string document IDs. */
    private function withStringIds(array $products): array
    {
        foreach ($products as $key => $product) {
            $products[$key]['id'] = (string) $product['id'];
        }
        return $products;
    }
}
