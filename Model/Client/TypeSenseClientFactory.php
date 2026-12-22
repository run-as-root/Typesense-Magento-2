<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Client;

use GuzzleHttp\Client as GuzzleClient;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use Typesense\Client;

class TypeSenseClientFactory implements TypeSenseClientFactoryInterface
{
    private const INDEXING_CONNECT_TIMEOUT_SECONDS = 5;
    private const INDEXING_RETRIES = 1;

    public function __construct(
        private readonly TypeSenseConfigInterface $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function create(?int $storeId = null): Client
    {
        return new Client($this->settings($storeId));
    }

    /**
     * Typesense answers an import only after it has indexed the whole batch, embeddings included, and while it does,
     * its other requests (deleting documents, listing collections, switching an alias) can take as long. The SDK has
     * no timeout option, and the HTTP client it discovers may follow PHP's default_socket_timeout, which a busy node
     * exceeds. So indexing brings its own HTTP client with the configured timeout.
     *
     * Typesense goes on with a request that ran into the timeout, so it is sent only once more: with the default
     * timeout the two attempts of a request stay below the five minutes that other work waits for the lock of the
     * store view.
     */
    public function createForIndexing(?int $storeId = null): Client
    {
        $settings = $this->settings($storeId);
        $settings['num_retries'] = self::INDEXING_RETRIES;
        $settings['client'] = new GuzzleClient([
            'connect_timeout' => self::INDEXING_CONNECT_TIMEOUT_SECONDS,
            'timeout' => $this->config->getIndexingRequestTimeout($storeId),
            // A batch can exceed the size from which Guzzle asks for a "100 Continue" first.
            'expect' => false,
        ]);

        return new Client($settings);
    }

    /**
     * Returns the indexing client under the name it had in 1.4.1.
     *
     * @deprecated 1.5.0 imports are one kind of indexing request
     * @see TypeSenseClientFactory::createForIndexing()
     */
    public function createForImport(?int $storeId = null): Client
    {
        return $this->createForIndexing($storeId);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(?int $storeId): array
    {
        return [
            'api_key' => $this->config->getApiKey($storeId),
            'nodes' => [
                [
                    'host' => $this->config->getHost($storeId),
                    'port' => (string) $this->config->getPort($storeId),
                    'protocol' => $this->config->getProtocol($storeId),
                ],
            ],
            'logger' => $this->logger,
        ];
    }
}
