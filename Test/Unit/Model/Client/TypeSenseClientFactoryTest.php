<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Client;

use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use RunAsRoot\TypeSense\Model\Client\TypeSenseClientFactory;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use Typesense\Client;
use Typesense\Lib\Configuration;

/**
 * create() leaves the HTTP client to the Typesense SDK's auto-discovery, which runs when the client is built and
 * conflicts with the Phalcon HTTP factory on CI: integration tests with a real Typesense server cover it.
 * createForIndexing() brings its own HTTP client, so no discovery runs here.
 */
final class TypeSenseClientFactoryTest extends TestCase
{
    public function test_class_exists(): void
    {
        self::assertTrue(class_exists(TypeSenseClientFactory::class));
    }

    public function test_indexing_client_waits_the_configured_seconds_for_typesense_to_answer(): void
    {
        $httpClient = $this->httpClientOf($this->createSubject()->createForIndexing(3));

        self::assertInstanceOf(GuzzleClient::class, $httpClient);
        self::assertSame(90, $httpClient->getConfig('timeout'));
    }

    public function test_import_client_is_the_indexing_client(): void
    {
        $httpClient = $this->httpClientOf($this->createSubject()->createForImport(3));

        self::assertInstanceOf(GuzzleClient::class, $httpClient);
        self::assertSame(90, $httpClient->getConfig('timeout'));
    }

    public function test_indexing_client_gives_up_connecting_after_five_seconds(): void
    {
        $httpClient = $this->httpClientOf($this->createSubject()->createForIndexing(3));

        self::assertInstanceOf(GuzzleClient::class, $httpClient);
        self::assertSame(5, $httpClient->getConfig('connect_timeout'));
    }

    public function test_indexing_client_skips_the_wait_for_a_100_continue_answer(): void
    {
        $httpClient = $this->httpClientOf($this->createSubject()->createForIndexing(3));

        self::assertInstanceOf(GuzzleClient::class, $httpClient);
        self::assertFalse($httpClient->getConfig('expect'));
    }

    public function test_indexing_client_sends_an_unanswered_request_once_more(): void
    {
        $configuration = $this->configurationOf($this->createSubject()->createForIndexing(3));

        self::assertSame(1.0, $configuration->getNumRetries());
    }

    public function test_indexing_client_connects_to_the_node_of_the_store_view(): void
    {
        $configuration = $this->configurationOf($this->createSubject()->createForIndexing(3));
        $node = $configuration->getNodes()[0];

        self::assertSame('https://typesense.example.com:443', $node->url());
        self::assertSame('admin-key-of-store-3', $configuration->getApiKey());
    }

    private function createSubject(): TypeSenseClientFactory
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getApiKey')->willReturnCallback(
            static fn (?int $storeId): string => "admin-key-of-store-{$storeId}",
        );
        $config->method('getHost')->willReturn('typesense.example.com');
        $config->method('getPort')->willReturn(443);
        $config->method('getProtocol')->willReturn('https');
        $config->method('getIndexingRequestTimeout')->willReturnMap([[3, 90]]);

        return new TypeSenseClientFactory($config, $this->createStub(LoggerInterface::class));
    }

    private function httpClientOf(Client $client): object
    {
        return $this->configurationOf($client)->getClient();
    }

    private function configurationOf(Client $client): Configuration
    {
        return (new ReflectionProperty(Client::class, 'config'))->getValue($client);
    }
}
