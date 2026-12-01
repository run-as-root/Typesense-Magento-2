<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\ParentIdResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductIndexer;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;

final class ProductIndexerTest extends TestCase
{
    private ReindexDispatcher&MockObject $dispatcher;
    private ParentIdResolver&MockObject $parentIdResolver;
    private ProductIndexer $sut;

    protected function setUp(): void
    {
        $this->dispatcher = $this->createMock(ReindexDispatcher::class);
        $this->parentIdResolver = $this->createMock(ParentIdResolver::class);
        $this->sut = new ProductIndexer($this->dispatcher, $this->parentIdResolver);
    }

    public function test_execute_list_adds_parent_ids(): void
    {
        $this->parentIdResolver->method('getParentIds')->with([101])->willReturn([42]);
        $this->dispatcher->expects(self::once())->method('dispatch')->with('product', [101, 42]);

        $this->sut->executeList(['101']);
    }

    public function test_execute_row_adds_parent_ids(): void
    {
        $this->parentIdResolver->method('getParentIds')->with([101])->willReturn([42]);
        $this->dispatcher->expects(self::once())->method('dispatch')->with('product', [101, 42]);

        $this->sut->executeRow('101');
    }

    public function test_execute_deduplicates_ids_already_requested(): void
    {
        $this->parentIdResolver->method('getParentIds')->willReturn([42]);
        $this->dispatcher->expects(self::once())->method('dispatch')->with('product', [42, 101]);

        $this->sut->execute([42, 101]);
    }

    public function test_execute_full_dispatches_a_full_reindex_without_resolving_parents(): void
    {
        $this->parentIdResolver->expects(self::never())->method('getParentIds');
        $this->dispatcher->expects(self::once())->method('dispatch')->with('product');

        $this->sut->executeFull();
    }

    public function test_execute_list_with_no_ids_does_nothing(): void
    {
        $this->dispatcher->expects(self::never())->method('dispatch');

        $this->sut->executeList([]);
        $this->sut->execute([]);
    }
}
