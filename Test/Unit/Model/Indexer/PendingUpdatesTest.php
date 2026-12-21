<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\PendingUpdates;

final class PendingUpdatesTest extends TestCase
{
    public function test_add_writes_one_row_per_entity(): void
    {
        $inserted = new \ArrayObject();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insertMultiple')->willReturnCallback(
            static function (string $table, array $rows) use ($inserted): int {
                $inserted->append([$table, $rows]);

                return count($rows);
            },
        );

        $this->buildSut($connection)->add('product', 3, ['9', 5]);

        self::assertSame(
            [[
                'prefix_run_as_root_typesense_pending_update',
                [
                    ['entity_type' => 'product', 'store_id' => 3, 'entity_id' => 9],
                    ['entity_type' => 'product', 'store_id' => 3, 'entity_id' => 5],
                ],
            ]],
            $inserted->getArrayCopy(),
        );
    }

    public function test_add_splits_many_entities_into_several_statements(): void
    {
        $rowCounts = new \ArrayObject();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::exactly(3))->method('insertMultiple')->willReturnCallback(
            static function (string $table, array $rows) use ($rowCounts): int {
                $rowCounts->append(count($rows));

                return count($rows);
            },
        );

        $this->buildSut($connection)->add('product', 3, range(1, 2001));

        self::assertSame([1000, 1000, 1], $rowCounts->getArrayCopy());
    }

    public function test_add_without_entities_writes_nothing(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('insertMultiple');

        $this->buildSut($connection)->add('product', 3, []);
    }

    public function test_last_id_is_the_newest_note_of_one_entity_type_and_store(): void
    {
        $query = new \ArrayObject();
        $select = $this->recordSelect($query);
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchOne')->with($select)->willReturn('41');

        self::assertSame(41, $this->buildSut($connection)->lastId('product', 3));
        self::assertSame(
            [
                ['from', 'prefix_run_as_root_typesense_pending_update', ['MAX(pending_id)']],
                ['where', 'store_id = ?', 3],
                ['where', 'entity_type = ?', 'product'],
            ],
            $query->getArrayCopy(),
        );
    }

    public function test_last_id_is_zero_when_nothing_is_noted(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->recordSelect(new \ArrayObject()));
        $connection->expects(self::once())->method('fetchOne')->willReturn(null);

        self::assertSame(0, $this->buildSut($connection)->lastId('product', 3));
    }

    public function test_batch_holds_each_entity_once_up_to_the_given_note_and_size(): void
    {
        $query = new \ArrayObject();
        $select = $this->recordSelect($query);
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchCol')->with($select)->willReturn(['7', '12']);

        self::assertSame([7, 12], $this->buildSut($connection)->getBatch('product', 3, 41, 500));
        self::assertSame(
            [
                ['distinct'],
                ['from', 'prefix_run_as_root_typesense_pending_update', ['entity_id']],
                ['where', 'store_id = ?', 3],
                ['where', 'entity_type = ?', 'product'],
                ['where', 'pending_id <= ?', 41],
                ['order', 'entity_id ASC'],
                ['limit', 500],
            ],
            $query->getArrayCopy(),
        );
    }

    public function test_remove_keeps_newer_notes_of_the_given_entities(): void
    {
        $deleted = new \ArrayObject();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('delete')->willReturnCallback(
            static function (string $table, array $where) use ($deleted): int {
                $deleted->append([$table, $where]);

                return 2;
            },
        );

        $this->buildSut($connection)->remove('product', 3, [7, 12], 41);

        self::assertSame(
            [[
                'prefix_run_as_root_typesense_pending_update',
                [
                    'store_id = ?' => 3,
                    'entity_type = ?' => 'product',
                    'entity_id IN (?)' => [7, 12],
                    'pending_id <= ?' => 41,
                ],
            ]],
            $deleted->getArrayCopy(),
        );
    }

    public function test_remove_without_entities_deletes_nothing(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('delete');

        $this->buildSut($connection)->remove('product', 3, [], 41);
    }

    private function recordSelect(\ArrayObject $query): Select&Stub
    {
        $select = $this->createStub(Select::class);
        $select->method('distinct')->willReturnCallback(
            static function () use ($query, $select): Select {
                $query->append(['distinct']);

                return $select;
            },
        );
        $select->method('from')->willReturnCallback(
            static function (string $table, array $columns) use ($query, $select): Select {
                $query->append(['from', $table, $columns]);

                return $select;
            },
        );
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value) use ($query, $select): Select {
                $query->append(['where', $condition, $value]);

                return $select;
            },
        );
        $select->method('order')->willReturnCallback(
            static function (string $order) use ($query, $select): Select {
                $query->append(['order', $order]);

                return $select;
            },
        );
        $select->method('limit')->willReturnCallback(
            static function (int $count) use ($query, $select): Select {
                $query->append(['limit', $count]);

                return $select;
            },
        );

        return $select;
    }

    private function buildSut(AdapterInterface&MockObject $connection): PendingUpdates
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'prefix_' . $table);

        return new PendingUpdates($resource);
    }
}
