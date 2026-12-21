<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Queue\Publisher;

use Magento\Framework\MessageQueue\PublisherInterface;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Queue\Publisher\ReindexPublisher;

final class ReindexPublisherTest extends TestCase
{
    public function test_publish_defaults_attempt_to_zero(): void
    {
        $queue = $this->createMock(PublisherInterface::class);
        $queue->expects(self::once())->method('publish')->with(
            'typesense.reindex.product.partial',
            json_encode(['entity_type' => 'product', 'store_id' => null, 'entity_ids' => [3], 'attempt' => 0]),
        );

        (new ReindexPublisher($queue))->publish('product', null, [3]);
    }

    public function test_publish_carries_attempt(): void
    {
        $queue = $this->createMock(PublisherInterface::class);
        $queue->expects(self::once())->method('publish')->with(
            'typesense.reindex.follow_up',
            json_encode(['entity_type' => 'product', 'store_id' => 1, 'entity_ids' => [3, 4], 'attempt' => 2]),
        );

        (new ReindexPublisher($queue))->publish('product', 1, ['3', 4], 2);
    }

    public function test_full_product_rebuild_has_its_own_topic(): void
    {
        $queue = $this->createMock(PublisherInterface::class);
        $queue->expects(self::once())->method('publish')->with(
            'typesense.reindex.product.full',
            json_encode(['entity_type' => 'product', 'store_id' => 1, 'entity_ids' => [], 'attempt' => 0]),
        );

        (new ReindexPublisher($queue))->publish('product', 1);
    }

    public function test_other_entity_types_share_the_general_topic(): void
    {
        $topics = [];
        $queue = $this->createStub(PublisherInterface::class);
        $queue->method('publish')->willReturnCallback(
            static function (string $topic) use (&$topics): void {
                $topics[] = $topic;
            },
        );
        $publisher = new ReindexPublisher($queue);

        $publisher->publish('category', 1);
        $publisher->publish('category', null, [8]);
        $publisher->publish();

        self::assertSame(['typesense.reindex', 'typesense.reindex', 'typesense.reindex'], $topics);
    }

    public function test_update_of_one_store_goes_to_the_follow_up_topic_for_every_entity_type(): void
    {
        $topics = [];
        $queue = $this->createStub(PublisherInterface::class);
        $queue->method('publish')->willReturnCallback(
            static function (string $topic) use (&$topics): void {
                $topics[] = $topic;
            },
        );
        $publisher = new ReindexPublisher($queue);

        $publisher->publish('product', 2, [8]);
        $publisher->publish('category', 2, [8]);

        self::assertSame(['typesense.reindex.follow_up', 'typesense.reindex.follow_up'], $topics);
    }
}
