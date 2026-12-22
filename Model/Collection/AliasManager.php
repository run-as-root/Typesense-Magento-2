<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Collection;

use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\AliasManagerInterface;
use RunAsRoot\TypeSense\Model\Client\TypeSenseClientFactory;
use Typesense\Exceptions\ObjectNotFound;

class AliasManager implements AliasManagerInterface
{
    public function __construct(
        private readonly TypeSenseClientFactory $clientFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function upsertAlias(string $aliasName, string $collectionName, ?int $storeId = null): array
    {
        $result = $this->clientFactory->createForIndexing($storeId)->aliases->upsert($aliasName, [
            'collection_name' => $collectionName,
        ]);
        $this->logger->info("Upserted alias {$aliasName} → {$collectionName}");

        return $result;
    }

    public function getAlias(string $aliasName, ?int $storeId = null): array
    {
        return $this->clientFactory->createForIndexing($storeId)->aliases[$aliasName]->retrieve();
    }

    public function deleteAlias(string $aliasName, ?int $storeId = null): array
    {
        $result = $this->clientFactory->createForIndexing($storeId)->aliases[$aliasName]->delete();
        $this->logger->info("Deleted alias: {$aliasName}");

        return $result;
    }

    public function listAliases(?int $storeId = null): array
    {
        return $this->clientFactory->createForIndexing($storeId)->aliases->retrieve();
    }

    public function aliasExists(string $aliasName, ?int $storeId = null): bool
    {
        try {
            $this->getAlias($aliasName, $storeId);
            return true;
        } catch (ObjectNotFound) {
            return false;
        }
    }
}
