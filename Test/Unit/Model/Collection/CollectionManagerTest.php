<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Collection;

use PHPUnit\Framework\MockObject\MockObject;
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
    private Collections&MockObject $collections;
    private CollectionManager $subject;

    protected function setUp(): void
    {
        $this->collections = $this->createMock(Collections::class);
        $client = $this->createStub(Client::class);
        $client->collections = $this->collections;

        $clientFactory = $this->createMock(TypeSenseClientFactory::class);
        $clientFactory->method('createForIndexing')->with(3)->willReturn($client);
        $clientFactory->expects(self::never())->method('create');

        $this->subject = new CollectionManager($clientFactory, $this->createStub(LoggerInterface::class));
    }

    public function test_creates_the_collection_under_the_given_name(): void
    {
        $this->collections->expects(self::once())
            ->method('create')
            ->with(['name' => 'rar_product_de_v2', 'fields' => []])
            ->willReturn(['name' => 'rar_product_de_v2']);

        $created = $this->subject->createCollection('rar_product_de_v2', ['name' => 'ignored', 'fields' => []], 3);

        self::assertSame(['name' => 'rar_product_de_v2'], $created);
    }

    public function test_lists_the_collections(): void
    {
        $this->collections->method('retrieve')->willReturn([['name' => 'rar_product_de_v2']]);

        self::assertSame([['name' => 'rar_product_de_v2']], $this->subject->listCollections(3));
    }

    public function test_reads_a_collection(): void
    {
        $this->stubCollection('rar_product_de_v2')->method('retrieve')->willReturn(['num_documents' => 7]);

        self::assertSame(['num_documents' => 7], $this->subject->getCollection('rar_product_de_v2', 3));
    }

    public function test_deletes_a_collection(): void
    {
        $collection = $this->stubCollection('rar_product_de_v1');
        $collection->expects(self::once())->method('delete')->willReturn(['name' => 'rar_product_de_v1']);

        self::assertSame(['name' => 'rar_product_de_v1'], $this->subject->deleteCollection('rar_product_de_v1', 3));
    }

    public function test_a_collection_that_typesense_does_not_know_does_not_exist(): void
    {
        $this->stubCollection('rar_product_de_v9')->method('retrieve')
            ->willThrowException(new ObjectNotFound('not found'));

        self::assertFalse($this->subject->collectionExists('rar_product_de_v9', 3));
    }

    private function stubCollection(string $name): Collection&MockObject
    {
        $collection = $this->createMock(Collection::class);
        $this->collections->method('offsetGet')->with($name)->willReturn($collection);

        return $collection;
    }
}
