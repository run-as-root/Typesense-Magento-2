<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Collection;

use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Model\Client\TypeSenseClientFactory;
use Typesense\Exceptions\ObjectNotFound;

class CollectionManager implements CollectionManagerInterface
{
    public function __construct(
        private readonly TypeSenseClientFactory $clientFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function createCollection(string $name, array $schema, ?int $storeId = null): array
    {
        $schema['name'] = $name;
        $result = $this->clientFactory->createForIndexing($storeId)->collections->create($schema);
        $this->logger->info("Created Typesense collection: {$name}");

        return $result;
    }

    public function deleteCollection(string $name, ?int $storeId = null): array
    {
        $result = $this->clientFactory->createForIndexing($storeId)->collections[$name]->delete();
        $this->logger->info("Deleted Typesense collection: {$name}");

        return $result;
    }

    public function getCollection(string $name, ?int $storeId = null): array
    {
        return $this->clientFactory->createForIndexing($storeId)->collections[$name]->retrieve();
    }

    public function listCollections(?int $storeId = null): array
    {
        return $this->clientFactory->createForIndexing($storeId)->collections->retrieve();
    }

    public function collectionExists(string $name, ?int $storeId = null): bool
    {
        try {
            $this->getCollection($name, $storeId);
            return true;
        } catch (ObjectNotFound) {
            return false;
        }
    }
}
