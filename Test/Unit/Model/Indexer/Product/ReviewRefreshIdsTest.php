<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\ReviewRefreshIds;

final class ReviewRefreshIdsTest extends TestCase
{
    private const FLAG_PATH = 'run_as_root_typesense/indexing/review_refresh_variants';

    public function test_flag_off_returns_only_the_reviewed_product_without_querying(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');

        self::assertSame([17], $this->createSut($this->createScopeConfig(false), $resource)->forProduct(17));
    }

    public function test_flag_on_adds_the_children_of_the_reviewed_product(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('distinct')->willReturnSelf();
        $select->method('from')->with('catalog_product_relation', ['child_id'])->willReturnSelf();
        $select->expects(self::once())->method('where')->with('parent_id = ?', 17)->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchCol')->with($select)->willReturn(['101', '102', '101']);

        self::assertSame(
            [17, 101, 102],
            $this->createSut($this->createScopeConfig(true), $this->createResource($connection))->forProduct(17),
        );
    }

    public function test_flag_on_without_children_returns_only_the_reviewed_product(): void
    {
        $select = $this->createStub(Select::class);
        $select->method('distinct')->willReturnSelf();
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturn([]);

        self::assertSame(
            [17],
            $this->createSut($this->createScopeConfig(true), $this->createResource($connection))->forProduct(17),
        );
    }

    private function createScopeConfig(bool $enabled): ScopeConfigInterface
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path): bool => $path === self::FLAG_PATH && $enabled,
        );

        return $scopeConfig;
    }

    private function createResource(AdapterInterface $connection): ResourceConnection
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return $resource;
    }

    private function createSut(ScopeConfigInterface $scopeConfig, ResourceConnection $resource): ReviewRefreshIds
    {
        return new ReviewRefreshIds($scopeConfig, $resource);
    }
}
