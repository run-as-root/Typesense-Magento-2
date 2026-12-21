<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Queue\Consumer;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\EntityIndexerInterface;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\StoreRebuildingException;
use RunAsRoot\TypeSense\Queue\Consumer\ReindexConsumer;
use RunAsRoot\TypeSense\Queue\Publisher\ReindexPublisher;

final class ReindexConsumerTest extends TestCase
{
    private function createConsumer(
        IndexerOrchestratorInterface $orchestrator,
        ?LoggerInterface $logger = null,
        ?ReindexPublisher $publisher = null,
    ): ReindexConsumer {
        return new ReindexConsumer(
            $orchestrator,
            new EntityIndexerPool(['product' => $this->createStub(EntityIndexerInterface::class)]),
            $logger ?? $this->createStub(LoggerInterface::class),
            $publisher ?? $this->createStub(ReindexPublisher::class),
        );
    }

    public function test_store_message_reindexes_that_store(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => 2, 'entity_ids' => [], 'attempt' => 0]);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())->method('reindexStore')->with('product', 2);
        $orchestrator->expects(self::never())->method('reindex');
        $orchestrator->expects(self::never())->method('reindexAll');

        $this->createConsumer($orchestrator)->process($message);
    }

    public function test_message_without_store_keeps_the_old_path(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => null, 'entity_ids' => []]);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())->method('reindex')->with('product', []);
        $orchestrator->expects(self::never())->method('reindexStore');

        $this->createConsumer($orchestrator)->process($message);
    }

    public function test_partial_message_with_a_store_updates_only_that_store(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => 2, 'entity_ids' => [7]]);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())->method('reindexStoreEntities')->with('product', 2, [7]);
        $orchestrator->expects(self::never())->method('reindex');
        $orchestrator->expects(self::never())->method('reindexStore');
        $orchestrator->expects(self::never())->method('reindexIdleStores');

        $this->createConsumer($orchestrator)->process($message);
    }

    public function test_follow_up_that_timed_out_on_a_running_rebuild_is_queued_again_without_using_an_attempt(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => 2, 'entity_ids' => [7], 'attempt' => 4]);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexStoreEntities')->willThrowException(new StoreRebuildingException('still rebuilding'));
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::once())->method('publish')->with('product', 2, [7], 4);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $this->createConsumer($orchestrator, $logger, $publisher)->process($message);
    }

    public function test_partial_message_without_a_store_updates_the_idle_stores(): void
    {
        $message = json_encode(['entity_type' => 'product', 'entity_ids' => [7, 8]]);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())->method('reindexIdleStores')->with('product', [7, 8])->willReturn([]);
        $orchestrator->expects(self::never())->method('reindex');
        $orchestrator->expects(self::never())->method('reindexStoreEntities');
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::never())->method('publish');

        $this->createConsumer(orchestrator: $orchestrator, publisher: $publisher)->process($message);
    }

    public function test_partial_update_queues_a_fresh_follow_up_for_each_busy_store(): void
    {
        $message = json_encode(['entity_type' => 'product', 'entity_ids' => [7, 8], 'attempt' => 2]);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexIdleStores')->willReturn([3, 5]);
        $published = [];
        $publisher = $this->createStub(ReindexPublisher::class);
        $publisher->method('publish')->willReturnCallback(
            static function (?string $entityType, ?int $storeId, array $entityIds, int $attempt) use (&$published): void {
                $published[] = [$entityType, $storeId, $entityIds, $attempt];
            },
        );

        $this->createConsumer(orchestrator: $orchestrator, publisher: $publisher)->process($message);

        self::assertSame([['product', 3, [7, 8], 0], ['product', 5, [7, 8], 0]], $published);
    }

    public function test_failed_store_reindex_is_logged_and_never_retried(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => 2, 'entity_ids' => []]);
        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexStore')->willThrowException(new \RuntimeException('boom'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::never())->method('publish');

        $consumer = $this->createConsumer($orchestrator, $logger, $publisher);
        $consumer->process($message);
    }

    public function test_process_calls_reindex_with_entity_type(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => null]);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())
            ->method('reindex')
            ->with('product');

        $orchestrator->expects(self::never())->method('reindexAll');

        $this->createConsumer($orchestrator)->process($message);
    }

    public function test_process_calls_reindex_all_when_no_entity_type(): void
    {
        $message = json_encode(['entity_type' => null, 'store_id' => null]);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())->method('reindexAll');
        $orchestrator->expects(self::never())->method('reindex');

        $this->createConsumer($orchestrator)->process($message);
    }

    public function test_process_logs_error_on_exception(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => null]);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindex')
            ->willThrowException(new \RuntimeException('Typesense unavailable'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                self::stringContains('Typesense unavailable'),
                self::arrayHasKey('entity_type'),
            );

        $this->createConsumer($orchestrator, $logger)->process($message);
    }

    public function test_partial_failure_republishes_with_next_attempt_instead_of_throwing(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => 2, 'entity_ids' => [7, 9]]);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexStoreEntities')
            ->willThrowException(new \RuntimeException('Typesense unavailable'));
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::once())->method('publish')->with('product', 2, [7, 9], 1);

        $this->createConsumer(orchestrator: $orchestrator, publisher: $publisher)->process($message);
    }

    public function test_partial_error_republishes_with_next_attempt_instead_of_escaping(): void
    {
        $message = json_encode(['entity_type' => 'product', 'store_id' => 2, 'entity_ids' => [7, 9]]);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexStoreEntities')->willThrowException(new \TypeError('bad document'));
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::once())->method('publish')->with('product', 2, [7, 9], 1);

        $this->createConsumer(orchestrator: $orchestrator, publisher: $publisher)->process($message);
    }

    public function test_partial_failure_increments_existing_attempt(): void
    {
        $message = json_encode(['entity_type' => 'product', 'entity_ids' => [7], 'attempt' => 2]);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexIdleStores')
            ->willThrowException(new \RuntimeException('Typesense unavailable'));
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::once())->method('publish')->with('product', null, [7], 3);

        $this->createConsumer(orchestrator: $orchestrator, publisher: $publisher)->process($message);
    }

    public function test_partial_failure_on_fifth_attempt_logs_ids_and_stops_retrying(): void
    {
        $message = json_encode(['entity_type' => 'product', 'entity_ids' => [7, 9], 'attempt' => 4]);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexIdleStores')
            ->willThrowException(new \RuntimeException('Typesense unavailable'));
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::never())->method('publish');

        $errors = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            function (string $msg, array $context = []) use (&$errors): void {
                $errors[] = [$msg, $context];
            },
        );

        $consumer = $this->createConsumer($orchestrator, $logger, $publisher);
        $consumer->process($message);

        $giveUp = array_values(array_filter($errors, fn(array $e): bool => ($e[1]['entity_ids'] ?? null) === [7, 9]));
        self::assertCount(1, $giveUp);
    }

    public function test_invalid_jobs_never_reach_the_indexer_or_retry_queue(): void
    {
        $messages = [
            'not JSON', '{}', '[]', '{"entity_type":"unknown","entity_ids":[7]}',
            '{"entity_type":"product","entity_ids":{}}', '{"entity_type":false}', '{"entity_type":""}',
            '{"entity_type":"product","entity_id":19}', '{"entity_type":"product","store":2}',
            '{"entity_type":null,"entity_ids":[1]}', '{"entity_type":null,"store_id":1}',
            '{"entity_type":"product","store_id":-2}', '{"entity_type":"product","entity_ids":"5"}',
            '{"entity_type":"product","entity_ids":[0]}', '{"entity_type":"product","attempt":-1}',
            '{"entity_type":"product","entity_ids":null}', '{"entity_type":"product","entity_ids":[true]}',
        ];
        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        foreach (['reindex', 'reindexStore', 'reindexStoreEntities', 'reindexIdleStores', 'reindexAll'] as $method) {
            $orchestrator->expects(self::never())->method($method);
        }
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::never())->method('publish');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(count($messages)))->method('error')
            ->with('Discarded malformed Typesense reindex message.');
        $consumer = $this->createConsumer($orchestrator, $logger, $publisher);
        foreach ($messages as $message) {
            $consumer->process($message);
        }
    }

    public function test_full_reindex_failure_only_logs(): void
    {
        $message = json_encode(['entity_type' => null]);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexAll')
            ->willThrowException(new \RuntimeException('Typesense unavailable'));
        $publisher = $this->createMock(ReindexPublisher::class);
        $publisher->expects(self::never())->method('publish');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $consumer = $this->createConsumer($orchestrator, $logger, $publisher);
        $consumer->process($message);
    }
}
