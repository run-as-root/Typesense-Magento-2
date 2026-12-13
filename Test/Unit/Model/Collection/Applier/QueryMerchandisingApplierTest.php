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
use RunAsRoot\TypeSense\Api\Data\QueryMerchandisingInterface;
use RunAsRoot\TypeSense\Api\QueryMerchandisingRepositoryInterface;
use RunAsRoot\TypeSense\Model\Collection\Applier\QueryMerchandisingApplier;
use RunAsRoot\TypeSense\Model\Curation\QueryMerchandisingSync;

final class QueryMerchandisingApplierTest extends TestCase
{
    private QueryMerchandisingSync&MockObject $sync;

    protected function setUp(): void
    {
        $this->sync = $this->createMock(QueryMerchandisingSync::class);
    }

    private function createSubject(
        QueryMerchandisingRepositoryInterface $repository,
        ?SearchCriteriaBuilder $searchCriteriaBuilder = null,
        ?LoggerInterface $logger = null,
    ): QueryMerchandisingApplier {
        return new QueryMerchandisingApplier(
            $repository,
            $searchCriteriaBuilder ?? $this->createStub(SearchCriteriaBuilder::class),
            $this->sync,
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    public function test_syncs_each_query_rule_of_the_store_into_new_collection(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->expects(self::once())
            ->method('addFilter')
            ->with('store_id', 3)
            ->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($criteria);

        $results = $this->createStub(SearchResultsInterface::class);
        $results->method('getItems')->willReturn([$this->rule(11), $this->rule(12)]);
        $repository = $this->createMock(QueryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->with($criteria)->willReturn($results);

        $synced = [];
        $this->sync->expects(self::exactly(2))
            ->method('sync')
            ->willReturnCallback(static function (...$args) use (&$synced): void {
                $synced[] = $args;
            });

        $sut = $this->createSubject($repository, $searchCriteriaBuilder);
        $sut->apply('product', 3, 'de', 'rar_product_de_v2');

        self::assertSame([[11, 3, 'de', 'rar_product_de_v2'], [12, 3, 'de', 'rar_product_de_v2']], $synced);
    }

    public function test_skips_non_product_entities(): void
    {
        $repository = $this->createMock(QueryMerchandisingRepositoryInterface::class);
        $repository->expects(self::never())->method('getList');
        $this->sync->expects(self::never())->method('sync');

        $this->createSubject($repository)->apply('category', 3, 'de', 'rar_category_de_v2');
    }

    public function test_failing_rule_does_not_stop_remaining_rules(): void
    {
        $searchCriteriaBuilder = $this->createStub(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($this->createStub(SearchCriteriaInterface::class));
        $results = $this->createStub(SearchResultsInterface::class);
        $results->method('getItems')->willReturn([$this->rule(11), $this->rule(12)]);
        $repository = $this->createStub(QueryMerchandisingRepositoryInterface::class);
        $repository->method('getList')->willReturn($results);

        $this->sync->expects(self::exactly(2))
            ->method('sync')
            ->willReturnCallback(static function (int $queryId): void {
                if ($queryId === 11) {
                    throw new \RuntimeException('typesense down');
                }
            });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->expectException(\RuntimeException::class);
        $sut = $this->createSubject($repository, $searchCriteriaBuilder, $logger);
        $sut->apply('product', 3, 'de', 'rar_product_de_v2');
    }

    private function rule(int $id): QueryMerchandisingInterface&Stub
    {
        $rule = $this->createStub(QueryMerchandisingInterface::class);
        $rule->method('getId')->willReturn($id);

        return $rule;
    }
}
