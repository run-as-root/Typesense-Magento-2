<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Client;

use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use Typesense\Client;

/**
 * Hands the indexing client to classes that ask for the client factory interface. di.xml injects it where a
 * request runs inside a rebuild.
 */
class IndexingClientFactory implements TypeSenseClientFactoryInterface
{
    public function __construct(
        private readonly TypeSenseClientFactory $clientFactory,
    ) {
    }

    public function create(?int $storeId = null): Client
    {
        return $this->clientFactory->createForIndexing($storeId);
    }
}
