<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\PendingUpdates;

final class PendingUpdatesTest extends TestCase
{
    public function test_add_writes_one_row_per_entity_in_ascending_order_and_keeps_existing_rows(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insertOnDuplicate')->with(
            'prefix_run_as_root_typesense_pending_update',
            [
                ['entity_type' => 'product', 'store_id' => 3, 'entity_id' => 5],
                ['entity_type' => 'product', 'store_id' => 3, 'entity_id' => 9],
            ],
            ['entity_id'],
        );

        $this->buildSut($connection)->add('product', 3, ['9', 5]);
    }

    public function test_add_splits_many_entities_into_several_statements(): void
    {
        $rowCounts = new \ArrayObject();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::exactly(3))->method('insertOnDuplicate')->willReturnCallback(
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
        $connection->expects(self::never())->method('insertOnDuplicate');

        $this->buildSut($connection)->add('product', 3, []);
    }

    public function test_get_reads_the_entities_of_one_entity_type_and_store(): void
    {
        $conditions = new \ArrayObject();
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value) use ($conditions, $select): Select {
                $conditions->append([$condition, $value]);

                return $select;
            },
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchCol')->with($select)->willReturn(['7', '12']);

        self::assertSame([7, 12], $this->buildSut($connection)->get('product', 3));
        self::assertSame([['entity_type = ?', 'product'], ['store_id = ?', 3]], $conditions->getArrayCopy());
    }

    public function test_remove_deletes_only_the_given_entities_of_that_entity_type_and_store(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('delete')->with(
            'prefix_run_as_root_typesense_pending_update',
            ['entity_type = ?' => 'product', 'store_id = ?' => 3, 'entity_id IN (?)' => [7, 12]],
        );

        $this->buildSut($connection)->remove('product', 3, [7, 12]);
    }

    public function test_remove_without_entities_deletes_nothing(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('delete');

        $this->buildSut($connection)->remove('product', 3, []);
    }

    private function buildSut(AdapterInterface&MockObject $connection): PendingUpdates
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'prefix_' . $table);

        return new PendingUpdates($resource);
    }
}
