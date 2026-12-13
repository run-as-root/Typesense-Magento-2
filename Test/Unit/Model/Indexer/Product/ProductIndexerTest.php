<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\ParentIdResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductIndexer;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;

final class ProductIndexerTest extends TestCase
{
    private ReindexDispatcher&MockObject $dispatcher;

    protected function setUp(): void
    {
        $this->dispatcher = $this->createMock(ReindexDispatcher::class);
    }

    private function createSubject(?ParentIdResolver $parentIdResolver = null): ProductIndexer
    {
        return new ProductIndexer(
            $this->dispatcher,
            $parentIdResolver ?? $this->createStub(ParentIdResolver::class),
            $this->createStub(ProductChanges::class),
        );
    }

    public function test_execute_list_adds_parent_ids(): void
    {
        $parentIdResolver = $this->createMock(ParentIdResolver::class);
        $parentIdResolver->method('getParentIds')->with([101])->willReturn([42]);
        $this->dispatcher->expects(self::once())->method('dispatch')->with('product', [101, 42]);

        $this->createSubject($parentIdResolver)->executeList(['101']);
    }

    public function test_execute_row_adds_parent_ids(): void
    {
        $parentIdResolver = $this->createMock(ParentIdResolver::class);
        $parentIdResolver->method('getParentIds')->with([101])->willReturn([42]);
        $this->dispatcher->expects(self::once())->method('dispatch')->with('product', [101, 42]);

        $this->createSubject($parentIdResolver)->executeRow('101');
    }

    public function test_execute_deduplicates_ids_already_requested(): void
    {
        $parentIdResolver = $this->createStub(ParentIdResolver::class);
        $parentIdResolver->method('getParentIds')->willReturn([42]);
        $this->dispatcher->expects(self::once())->method('dispatch')->with('product', [42, 101]);

        $this->createSubject($parentIdResolver)->execute([42, 101]);
    }

    public function test_execute_full_dispatches_a_full_reindex_without_resolving_parents(): void
    {
        $parentIdResolver = $this->createMock(ParentIdResolver::class);
        $parentIdResolver->expects(self::never())->method('getParentIds');
        $this->dispatcher->expects(self::once())->method('dispatch')->with('product');

        $this->createSubject($parentIdResolver)->executeFull();
    }

    public function test_execute_list_with_no_ids_does_nothing(): void
    {
        $this->dispatcher->expects(self::never())->method('dispatch');

        $sut = $this->createSubject();
        $sut->executeList([]);
        $sut->execute([]);
    }
}
