<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Framework\App\ResourceConnection;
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
            'External broker · check typesense.reindex.product.full, typesense.reindex.product.partial, '
                . 'typesense.reindex.follow_up',
            $this->buildSut(queueEnabled: true, connection: 'amqp')->queue(),
        );
    }

    public function test_queue_line_reports_direct_indexing_without_the_queue(): void
    {
        self::assertSame('Direct indexing', $this->buildSut(queueEnabled: false, connection: 'amqp')->queue());
    }

    private function buildSut(bool $queueEnabled, string $connection): IndexStatus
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
            $this->createStub(ResourceConnection::class),
        );
    }
}
