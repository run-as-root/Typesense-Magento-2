<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Collection;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Client\TypeSenseClientFactory;
use RunAsRoot\TypeSense\Model\Collection\CollectionManager;
use Typesense\Client;
use Typesense\Collection;
use Typesense\Collections;
use Typesense\Exceptions\ObjectNotFound;

/**
 * A rebuild creates, reads, lists and deletes collections while Typesense indexes the batches of other store
 * views, so these requests go through the indexing client and its timeout.
 */
final class CollectionManagerTest extends TestCase
{
    public function test_creates_the_collection_under_the_given_name(): void
    {
        $collections = $this->createMock(Collections::class);
        $collections->expects(self::once())
            ->method('create')
            ->with(['name' => 'rar_product_de_v2', 'fields' => []])
            ->willReturn(['name' => 'rar_product_de_v2']);

        $created = $this->createSubject($collections)
            ->createCollection('rar_product_de_v2', ['name' => 'ignored', 'fields' => []], 3);

        self::assertSame(['name' => 'rar_product_de_v2'], $created);
    }

    public function test_lists_the_collections(): void
    {
        $collections = $this->createStub(Collections::class);
        $collections->method('retrieve')->willReturn([['name' => 'rar_product_de_v2']]);

        self::assertSame([['name' => 'rar_product_de_v2']], $this->createSubject($collections)->listCollections(3));
    }

    public function test_reads_a_collection(): void
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('retrieve')->willReturn(['num_documents' => 7]);
        $subject = $this->createSubject($this->collectionsWith('rar_product_de_v2', $collection));

        self::assertSame(['num_documents' => 7], $subject->getCollection('rar_product_de_v2', 3));
    }

    public function test_deletes_a_collection(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('delete')->willReturn(['name' => 'rar_product_de_v1']);
        $subject = $this->createSubject($this->collectionsWith('rar_product_de_v1', $collection));

        self::assertSame(['name' => 'rar_product_de_v1'], $subject->deleteCollection('rar_product_de_v1', 3));
    }

    public function test_a_collection_that_typesense_does_not_know_does_not_exist(): void
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('retrieve')->willThrowException(new ObjectNotFound('not found'));
        $subject = $this->createSubject($this->collectionsWith('rar_product_de_v9', $collection));

        self::assertFalse($subject->collectionExists('rar_product_de_v9', 3));
    }

    private function createSubject(Collections $collections): CollectionManager
    {
        $client = $this->createStub(Client::class);
        $client->collections = $collections;

        $clientFactory = $this->createMock(TypeSenseClientFactory::class);
        $clientFactory->expects(self::once())->method('createForIndexing')->with(3)->willReturn($client);
        $clientFactory->expects(self::never())->method('create');

        return new CollectionManager($clientFactory, $this->createStub(LoggerInterface::class));
    }

    private function collectionsWith(string $name, Collection $collection): Collections
    {
        $collections = $this->createStub(Collections::class);
        $collections->method('offsetGet')->willReturnMap([[$name, $collection]]);

        return $collections;
    }
}
