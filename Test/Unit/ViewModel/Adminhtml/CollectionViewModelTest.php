<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\ViewModel\Adminhtml;

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\ViewModel\Adminhtml\CollectionViewModel;
use Typesense\Aliases;
use Typesense\Client;
use Typesense\Collections;

final class CollectionViewModelTest extends TestCase
{
    private TypeSenseClientFactoryInterface&Stub $clientFactory;

    protected function setUp(): void
    {
        $this->clientFactory = $this->createStub(TypeSenseClientFactoryInterface::class);
    }

    private function createSubject(?LoggerInterface $logger = null): CollectionViewModel
    {
        return new CollectionViewModel(
            $this->clientFactory,
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    public function test_get_collections_returns_array_on_success(): void
    {
        $expectedCollections = [
            ['name' => 'products_v1', 'num_documents' => 100, 'created_at' => 1700000000],
            ['name' => 'categories_v1', 'num_documents' => 50, 'created_at' => 1700000001],
        ];

        $collections = $this->createStub(Collections::class);
        $collections->method('retrieve')->willReturn($expectedCollections);

        $client = $this->createStub(Client::class);
        $client->collections = $collections;

        $this->clientFactory->method('create')->willReturn($client);

        $result = $this->createSubject()->getCollections();

        self::assertSame($expectedCollections, $result);
    }

    public function test_get_collections_returns_empty_array_on_exception(): void
    {
        $collections = $this->createStub(Collections::class);
        $collections->method('retrieve')->willThrowException(new \Exception('Connection refused'));

        $client = $this->createStub(Client::class);
        $client->collections = $collections;

        $this->clientFactory->method('create')->willReturn($client);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        self::assertSame([], $this->createSubject($logger)->getCollections());
    }

    public function test_get_alias_map_builds_correct_mapping(): void
    {
        $aliasesData = [
            'aliases' => [
                ['name' => 'products', 'collection_name' => 'products_v1'],
                ['name' => 'categories', 'collection_name' => 'categories_v1'],
            ],
        ];

        $aliases = $this->createStub(Aliases::class);
        $aliases->method('retrieve')->willReturn($aliasesData);

        $client = $this->createStub(Client::class);
        $client->aliases = $aliases;

        $this->clientFactory->method('create')->willReturn($client);

        $aliasMap = $this->createSubject()->getAliasMap();

        self::assertSame('products', $aliasMap['products_v1']);
        self::assertSame('categories', $aliasMap['categories_v1']);
    }

    public function test_get_alias_map_returns_empty_array_on_exception(): void
    {
        $aliases = $this->createStub(Aliases::class);
        $aliases->method('retrieve')->willThrowException(new \Exception('API error'));

        $client = $this->createStub(Client::class);
        $client->aliases = $aliases;

        $this->clientFactory->method('create')->willReturn($client);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        self::assertSame([], $this->createSubject($logger)->getAliasMap());
    }

    public function test_get_alias_map_skips_entries_with_empty_collection_name(): void
    {
        $aliasesData = [
            'aliases' => [
                ['name' => 'products', 'collection_name' => 'products_v1'],
                ['name' => 'broken_alias', 'collection_name' => ''],
            ],
        ];

        $aliases = $this->createStub(Aliases::class);
        $aliases->method('retrieve')->willReturn($aliasesData);

        $client = $this->createStub(Client::class);
        $client->aliases = $aliases;

        $this->clientFactory->method('create')->willReturn($client);

        $aliasMap = $this->createSubject()->getAliasMap();

        self::assertCount(1, $aliasMap);
        self::assertArrayHasKey('products_v1', $aliasMap);
        self::assertArrayNotHasKey('', $aliasMap);
    }
}
