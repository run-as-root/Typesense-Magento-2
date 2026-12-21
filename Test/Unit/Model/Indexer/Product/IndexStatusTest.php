<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\DefaultValueProvider;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\ImportHistory;
use RunAsRoot\TypeSense\Model\Indexer\Product\IndexStatus;

final class IndexStatusTest extends TestCase
{
    public function test_queue_line_names_the_product_queues_of_an_external_broker(): void
    {
        self::assertSame(
            'External broker · check typesense.reindex.product.full, typesense.reindex.product.partial',
            $this->buildSut(queueEnabled: true, connection: 'amqp')->queue(),
        );
    }

    public function test_queue_line_reports_direct_indexing_without_the_queue(): void
    {
        self::assertSame('Direct indexing', $this->buildSut(queueEnabled: false, connection: 'amqp')->queue());
    }

    public function test_queue_line_counts_the_messages_of_the_product_queues_in_the_database(): void
    {
        $conditions = new \ArrayObject();
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value) use ($conditions, $select): Select {
                $conditions[$condition] = $value;

                return $select;
            },
        );
        $db = $this->createStub(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchRow')->willReturn(['pending' => '3', 'oldest' => '2026-01-05 02:00:00']);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);

        self::assertSame(
            'Database queue · 3 pending · oldest update (UTC) 2026-01-05 02:00:00',
            $this->buildSut(queueEnabled: true, connection: 'db', resource: $resource)->queue(),
        );
        self::assertSame(
            ['typesense.reindex.product.full', 'typesense.reindex.product.partial'],
            $conditions['q.name IN (?)'],
        );
    }

    private function buildSut(bool $queueEnabled, string $connection, ?ResourceConnection $resource = null): IndexStatus
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isQueueEnabled')->willReturn($queueEnabled);
        $transport = $this->createStub(DefaultValueProvider::class);
        $transport->method('getConnection')->willReturn($connection);

        return new IndexStatus(
            $this->createStub(StoreRepositoryInterface::class),
            $config,
            $this->createStub(CollectionNameResolverInterface::class),
            $this->createStub(CollectionManagerInterface::class),
            $this->createStub(ImportHistory::class),
            $transport,
            $resource ?? $this->createStub(ResourceConnection::class),
        );
    }
}
