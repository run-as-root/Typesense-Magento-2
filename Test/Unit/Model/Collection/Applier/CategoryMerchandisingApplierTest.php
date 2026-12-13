<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Collection\Applier;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CategoryMerchandisingRepositoryInterface;
use RunAsRoot\TypeSense\Api\Data\CategoryMerchandisingInterface;
use RunAsRoot\TypeSense\Model\Collection\Applier\CategoryMerchandisingApplier;
use RunAsRoot\TypeSense\Model\Curation\CategoryMerchandisingSync;

final class CategoryMerchandisingApplierTest extends TestCase
{
    private CategoryMerchandisingSync&MockObject $sync;

    protected function setUp(): void
    {
        $this->sync = $this->createMock(CategoryMerchandisingSync::class);
    }

    private function createSubject(
        CategoryMerchandisingRepositoryInterface $repository,
        ?SearchCriteriaBuilder $searchCriteriaBuilder = null,
        ?LoggerInterface $logger = null,
    ): CategoryMerchandisingApplier {
        return new CategoryMerchandisingApplier(
            $repository,
            $searchCriteriaBuilder ?? $this->createStub(SearchCriteriaBuilder::class),
            $this->sync,
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    public function test_syncs_each_distinct_category_of_the_store_into_new_collection(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->expects(self::once())
            ->method('addFilter')
            ->with('store_id', 3)
            ->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($criteria);

        $results = $this->createStub(SearchResultsInterface::class);
        $results->method('getItems')->willReturn([$this->row(5), $this->row(7), $this->row(5)]);
        $repository = $this->createMock(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->with($criteria)->willReturn($results);

        $synced = [];
        $this->sync->expects(self::exactly(2))
            ->method('sync')
            ->willReturnCallback(static function (...$args) use (&$synced): void {
                $synced[] = $args;
            });

        $sut = $this->createSubject($repository, $searchCriteriaBuilder);
        $sut->apply('product', 3, 'de', 'rar_product_de_v2');

        self::assertSame([[5, 3, 'de', 'rar_product_de_v2'], [7, 3, 'de', 'rar_product_de_v2']], $synced);
    }

    public function test_skips_non_product_entities(): void
    {
        $repository = $this->createMock(CategoryMerchandisingRepositoryInterface::class);
        $repository->expects(self::never())->method('getList');
        $this->sync->expects(self::never())->method('sync');

        $this->createSubject($repository)->apply('cms_page', 3, 'de', 'rar_cms_page_de_v2');
    }

    public function test_failing_category_does_not_stop_remaining_categories(): void
    {
        $searchCriteriaBuilder = $this->createStub(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($this->createStub(SearchCriteriaInterface::class));
        $results = $this->createStub(SearchResultsInterface::class);
        $results->method('getItems')->willReturn([$this->row(5), $this->row(7)]);
        $repository = $this->createStub(CategoryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->willReturn($results);

        $this->sync->expects(self::exactly(2))
            ->method('sync')
            ->willReturnCallback(static function (int $categoryId): void {
                if ($categoryId === 5) {
                    throw new \RuntimeException('typesense down');
                }
            });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->expectException(\RuntimeException::class);
        $sut = $this->createSubject($repository, $searchCriteriaBuilder, $logger);
        $sut->apply('product', 3, 'de', 'rar_product_de_v2');
    }

    private function row(int $categoryId): CategoryMerchandisingInterface&Stub
    {
        $row = $this->createStub(CategoryMerchandisingInterface::class);
        $row->method('getCategoryId')->willReturn($categoryId);

        return $row;
    }
}
