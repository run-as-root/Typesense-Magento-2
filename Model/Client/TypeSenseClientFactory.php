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
    private const IMPORT_CONNECT_TIMEOUT_SECONDS = 5;
    private const IMPORT_TIMEOUT_SECONDS = 120;
    private const IMPORT_RETRIES = 1;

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
     * Typesense answers an import only after it has indexed the whole batch, embeddings included. The SDK has no
     * timeout option, and the HTTP client it discovers may follow PHP's default_socket_timeout, which a busy node
     * exceeds. So imports bring their own HTTP client with a fixed timeout.
     *
     * Typesense goes on indexing a request that ran into the timeout, so it is sent only once more: two attempts
     * stay below the five minutes that other work waits for the lock of the store view.
     */
    public function createForImport(?int $storeId = null): Client
    {
        $settings = $this->settings($storeId);
        $settings['num_retries'] = self::IMPORT_RETRIES;
        $settings['client'] = new GuzzleClient([
            'connect_timeout' => self::IMPORT_CONNECT_TIMEOUT_SECONDS,
            'timeout' => self::IMPORT_TIMEOUT_SECONDS,
            // A batch can exceed the size from which Guzzle asks for a "100 Continue" first.
            'expect' => false,
        ]);

        return new Client($settings);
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
