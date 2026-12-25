<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use Typesense\Exceptions\ObjectNotFound;

class SynonymPusher
{
    public function __construct(
        private readonly TypeSenseClientFactoryInterface $clientFactory,
    ) {
    }

    public function push(SynonymInterface $synonym, string $collectionName, ?int $storeId = null): void
    {
        $payload = ['synonyms' => $synonym->getSynonyms()];

        // Typesense treats any synonym carrying a root as one-way, so multi-way ones must omit it.
        if ($synonym->getType() === SynonymInterface::TYPE_ONE_WAY) {
            $payload['root'] = (string) $synonym->getRoot();
        }

        $client = $this->clientFactory->create($storeId);
        $client->collections[$collectionName]->synonyms->upsert($synonym->getTypesenseId(), $payload);
    }

    public function delete(string $typesenseId, string $collectionName, ?int $storeId = null): void
    {
        $client = $this->clientFactory->create($storeId);
        try {
            $client->collections[$collectionName]->synonyms[$typesenseId]->delete();
        } catch (ObjectNotFound) {
            // The synonym or its collection is already gone, which is the state we want.
        }
    }
}
