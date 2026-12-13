<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Category;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Category\CategoryProducts;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;
use RunAsRoot\TypeSense\Model\Indexer\Category\CategoryIndexer;

final class CategoryIndexerTest extends TestCase
{
    public function test_empty_id_list_does_not_trigger_a_full_reindex(): void
    {
        $dispatcher = $this->createMock(ReindexDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $sut = new CategoryIndexer($dispatcher, $this->createMock(CategoryProducts::class));

        $sut->executeList([]);
        $sut->execute([]);
    }

    public function test_id_list_is_reindexed_partially(): void
    {
        $dispatcher = $this->createMock(ReindexDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with('category', [4, 5]);

        $products = $this->createMock(CategoryProducts::class);
        $products->expects(self::once())->method('refresh')->with([4, 5]);
        (new CategoryIndexer($dispatcher, $products))->executeList(['4', '5']);
    }

    public function test_full_and_row_reindexes_go_through_the_dispatcher(): void
    {
        $dispatcher = $this->createMock(ReindexDispatcher::class);
        $calls = [];
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (string $type, array $ids = []) use (&$calls): void {
                $calls[] = [$type, $ids];
            },
        );
        $sut = new CategoryIndexer($dispatcher, $this->createMock(CategoryProducts::class));

        $sut->executeFull();
        $sut->executeRow('9');

        self::assertSame([['category', []], ['category', [9]]], $calls);
    }
}
