<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\SalesCountResolver;

final class SalesCountResolverTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private TypeSenseConfigInterface&MockObject $config;
    private TimezoneInterface&MockObject $timezone;
    private SalesCountResolver $sut;

    protected function setUp(): void
    {
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->timezone = $this->createMock(TimezoneInterface::class);

        $this->sut = new SalesCountResolver($this->resourceConnection, $this->config, $this->timezone);
    }

    public function test_zero_when_table_missing(): void
    {
        $this->connection->method('isTableExists')->willReturn(false);
        $this->connection->expects(self::never())->method('fetchAll');

        self::assertSame(0, $this->sut->getSalesCount(1, 3));
    }

    public function test_get_sales_count_returns_zero_for_unknown_product(): void
    {
        $this->stubQueries([], [['product_id' => '5', 'qty_ordered' => '10']]);

        self::assertSame(0, $this->sut->getSalesCount(999, 3));
    }

    public function test_get_sales_count_returns_aggregated_qty_for_known_product(): void
    {
        $this->stubQueries([], [
            ['product_id' => '5', 'qty_ordered' => '25'],
            ['product_id' => '7', 'qty_ordered' => '8'],
        ]);
        $this->sut->preload([5, 7], 3);

        self::assertSame(25, $this->sut->getSalesCount(5, 3));
        self::assertSame(8, $this->sut->getSalesCount(7, 3));
    }

    public function test_counts_only_rows_of_the_store(): void
    {
        $wheres = [];
        $this->stubQueries([], [], $wheres);

        $this->sut->preload([5], 3);

        self::assertContains(['store_id = ?', 3], $wheres);
    }

    public function test_period_zero_adds_no_date_condition(): void
    {
        $wheres = [];
        $this->config->method('getSalesCountPeriodDays')->willReturn(0);
        $this->stubQueries([], [], $wheres);

        $this->sut->preload([5], 3);

        self::assertContains(['store_id = ?', 3], $wheres);
        foreach ($wheres as [$condition]) {
            self::assertStringNotContainsString('period', $condition);
        }
    }

    public function test_period_counts_the_last_days(): void
    {
        $wheres = [];
        $this->config->method('getSalesCountPeriodDays')->with(3)->willReturn(30);
        $this->timezone->method('scopeDate')->with(3)->willReturn(new \DateTime('2026-12-11 10:00:00'));
        $this->stubQueries([], [], $wheres);

        $this->sut->preload([5], 3);

        self::assertContains(['period >= ?', '2026-11-11'], $wheres);
    }

    public function test_parent_count_adds_its_children(): void
    {
        $wheres = [];
        $this->stubQueries(
            [['parent_id' => '10', 'child_id' => '11'], ['parent_id' => '10', 'child_id' => '12']],
            [['product_id' => '11', 'qty_ordered' => '2'], ['product_id' => '12', 'qty_ordered' => '3']],
            $wheres,
        );

        $this->sut->preload([10], 3);

        self::assertSame(5, $this->sut->getSalesCount(10, 3));
        self::assertContains(['product_id IN (?)', [10, 11, 12]], $wheres);
    }

    public function test_parent_count_adds_its_own_rows(): void
    {
        $this->stubQueries(
            [['parent_id' => '10', 'child_id' => '11']],
            [['product_id' => '10', 'qty_ordered' => '4'], ['product_id' => '11', 'qty_ordered' => '2']],
        );

        $this->sut->preload([10], 3);

        self::assertSame(6, $this->sut->getSalesCount(10, 3));
    }

    public function test_preload_replaces_the_previous_batch(): void
    {
        $this->connection->method('isTableExists')->willReturn(true);
        $this->connection->method('select')->willReturnCallback(fn (): Select => $this->createSelect());
        $this->connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [],
            [['product_id' => '1', 'qty_ordered' => '3']],
            [],
            [['product_id' => '2', 'qty_ordered' => '9']],
            [],
            [['product_id' => '1', 'qty_ordered' => '7']],
        );

        $this->sut->preload([1], 3);
        self::assertSame(3, $this->sut->getSalesCount(1, 3));

        $this->sut->preload([2], 3);
        self::assertSame(9, $this->sut->getSalesCount(2, 3));
        self::assertSame(7, $this->sut->getSalesCount(1, 3));
    }

    public function test_unloaded_product_is_loaded_on_demand(): void
    {
        $wheres = [];
        $this->stubQueries([], [['product_id' => '4', 'qty_ordered' => '6']], $wheres);

        self::assertSame(6, $this->sut->getSalesCount(4, 8));
        self::assertContains(['store_id = ?', 8], $wheres);
    }

    public function test_product_loaded_for_another_store_is_loaded_again(): void
    {
        $this->connection->method('isTableExists')->willReturn(true);
        $this->connection->method('select')->willReturnCallback(fn (): Select => $this->createSelect());
        $this->connection->expects(self::exactly(4))->method('fetchAll')->willReturnOnConsecutiveCalls(
            [],
            [['product_id' => '1', 'qty_ordered' => '3']],
            [],
            [['product_id' => '1', 'qty_ordered' => '5']],
        );

        $this->sut->preload([1], 3);

        self::assertSame(3, $this->sut->getSalesCount(1, 3));
        self::assertSame(5, $this->sut->getSalesCount(1, 4));
    }

    public function test_preload_queries_once_per_batch(): void
    {
        $this->connection->method('isTableExists')->willReturn(true);
        $this->connection->method('select')->willReturnCallback(fn (): Select => $this->createSelect());
        $this->connection->expects(self::exactly(2))->method('fetchAll')->willReturn([]);

        $this->sut->preload([1, 2, 3], 3);
        $this->sut->getSalesCount(1, 3);
        $this->sut->getSalesCount(2, 3);
        $this->sut->getSalesCount(3, 3);
    }

    /**
     * @param list<array<string, string>> $relationRows
     * @param list<array<string, string>> $salesRows
     * @param list<array{0: string, 1: mixed}> $wheres collects the conditions of both selects
     */
    private function stubQueries(array $relationRows, array $salesRows, array &$wheres = []): void
    {
        $this->connection->method('isTableExists')->willReturn(true);
        $this->connection->method('select')->willReturnCallback(function () use (&$wheres): Select {
            return $this->createSelect($wheres);
        });
        $this->connection->method('fetchAll')->willReturnOnConsecutiveCalls($relationRows, $salesRows);
    }

    private function createSelect(array &$wheres = []): Select&MockObject
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value = null) use ($select, &$wheres): Select {
                $wheres[] = [$condition, $value];

                return $select;
            },
        );

        return $select;
    }
}
