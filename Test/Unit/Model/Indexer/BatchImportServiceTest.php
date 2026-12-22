<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Client\TypeSenseClientFactory;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\BatchImportService;
use Typesense\Client;
use Typesense\Collection;
use Typesense\Collections;
use Typesense\Documents;

final class BatchImportServiceTest extends TestCase
{
    public function test_chunk_documents_splits_by_batch_size(): void
    {
        $documents = [
            ['id' => '1', 'name' => 'Product 1'],
            ['id' => '2', 'name' => 'Product 2'],
            ['id' => '3', 'name' => 'Product 3'],
            ['id' => '4', 'name' => 'Product 4'],
            ['id' => '5', 'name' => 'Product 5'],
        ];

        $chunks = BatchImportService::chunkIterable($documents, 2);
        $result = iterator_to_array($chunks);

        self::assertCount(3, $result);
        self::assertCount(2, $result[0]);
        self::assertCount(2, $result[1]);
        self::assertCount(1, $result[2]);
    }

    public function test_chunk_documents_handles_exact_batch_size(): void
    {
        $documents = [
            ['id' => '1'],
            ['id' => '2'],
            ['id' => '3'],
            ['id' => '4'],
        ];

        $chunks = BatchImportService::chunkIterable($documents, 2);
        $result = iterator_to_array($chunks);

        self::assertCount(2, $result);
        self::assertCount(2, $result[0]);
        self::assertCount(2, $result[1]);
    }

    public function test_chunk_documents_handles_empty_iterable(): void
    {
        $chunks = BatchImportService::chunkIterable([], 10);
        $result = iterator_to_array($chunks);

        self::assertCount(0, $result);
    }

    public function test_chunk_documents_works_with_generator(): void
    {
        $generator = function (): \Generator {
            for ($i = 1; $i <= 7; $i++) {
                yield ['id' => (string) $i];
            }
        };

        $chunks = BatchImportService::chunkIterable($generator(), 3);
        $result = iterator_to_array($chunks);

        self::assertCount(3, $result);
        self::assertCount(3, $result[0]);
        self::assertCount(3, $result[1]);
        self::assertCount(1, $result[2]);
    }

    public function test_import_sends_the_batches_through_the_indexing_client(): void
    {
        $importedBatchSizes = [];
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::exactly(2))
            ->method('import')
            ->willReturnCallback(static function (array $batch, array $options) use (&$importedBatchSizes): array {
                self::assertSame(['action' => 'upsert'], $options);
                $importedBatchSizes[] = count($batch);

                return array_fill(0, count($batch), ['success' => true]);
            });
        $collection = $this->createStub(Collection::class);
        $collection->documents = $documents;
        $collections = $this->createStub(Collections::class);
        $collections->method('offsetGet')->willReturn($collection);
        $indexingClient = $this->createStub(Client::class);
        $indexingClient->collections = $collections;

        $clientFactory = $this->createMock(TypeSenseClientFactory::class);
        $clientFactory->expects(self::once())->method('createForIndexing')->with(3)->willReturn($indexingClient);
        $clientFactory->expects(self::never())->method('create');
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getBatchSize')->willReturn(2);

        $result = (new BatchImportService($clientFactory, $config, $this->createStub(LoggerInterface::class)))
            ->import('rar_product_de_v2', [['id' => '1'], ['id' => '2'], ['id' => '3']], 3);

        self::assertSame([2, 1], $importedBatchSizes);
        self::assertSame(['total' => 3, 'success' => 3, 'failed' => 0], $result);
    }
}
