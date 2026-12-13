<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Integration\Model\Indexer\Product;

use RunAsRoot\TypeSense\Api\EntityIndexerInterface;
use RunAsRoot\TypeSense\Model\Collection\ZeroDowntimeService;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexerOrchestrator;
use RunAsRoot\TypeSense\Test\Integration\MagentoTestCase;

/** @group integration */
final class ProductIndexerTest extends MagentoTestCase
{
    public function test_in_place_rebuild_prunes_stale_documents_across_batches(): void
    {
        $this->configure('indexing/zero_downtime_enabled', 0);
        $this->indexer->reindex('product');
        $collection = $this->client->collections[$this->alias];
        $count = $collection->retrieve()['num_documents'];
        self::assertGreaterThan(2, $count);
        $doc = $this->sampleProduct();
        $doc['id'] = '999999999';
        $collection->documents->create($doc);
        self::assertSame($count + 1, $collection->retrieve()['num_documents']);

        $this->indexer->reindex('product');
        self::assertSame($count, $collection->retrieve()['num_documents']);
    }

    public function test_partial_reindex_updates_changed_products(): void
    {
        $this->indexer->reindex('product');
        $doc = $this->sampleProduct();
        $product = $this->client->collections[$this->alias]->documents[$doc['id']];
        $product->update(['name' => 'Stale product']);
        self::assertSame('Stale product', $product->retrieve()['name']);
        $this->indexer->reindex('product', [(int) $doc['id']]);
        self::assertSame($doc['name'], $product->retrieve()['name']);
    }

    public function test_rollback_restores_the_last_live_collection(): void
    {
        $this->indexer->reindex('product');
        $alias = $this->client->aliases[$this->alias];
        $first = $alias->retrieve()['collection_name'];
        $this->indexer->reindex('product');
        self::assertNotSame($first, $alias->retrieve()['collection_name']);

        $this->objects->get(ZeroDowntimeService::class)->rollback('product', $this->storeCode, $this->storeId);
        self::assertSame($first, $alias->retrieve()['collection_name']);
    }

    public function test_per_document_rejection_keeps_the_live_alias(): void
    {
        $this->indexer->reindex('product');
        $alias = $this->client->aliases[$this->alias];
        $first = $alias->retrieve()['collection_name'];
        $invalid = $this->createStub(EntityIndexerInterface::class);
        $invalid->method('getSchemaFields')->willReturn([['name' => 'sku', 'type' => 'string']]);
        $invalid->method('buildDocuments')->willReturn([['id' => '1']]);
        $orchestrator = $this->objects->create(IndexerOrchestrator::class, [
            'indexerPool' => new EntityIndexerPool(['product' => $invalid]),
        ]);
        try {
            $orchestrator->reindex('product');
            self::fail('A rejected document must fail the reindex.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('rejected 1 of 1', $exception->getMessage());
        }
        self::assertSame($first, $alias->retrieve()['collection_name']);
    }

    public function test_a_failed_ranking_check_blocks_only_when_requested(): void
    {
        $this->indexer->reindex('product');
        $alias = $this->client->aliases[$this->alias];
        $first = $alias->retrieve()['collection_name'];
        $this->configure('search/ranking_checks', '[{"query":"*","include":["MISSING-TEST-SKU"]}]');
        $this->configure('search/block_on_ranking_failure', 1);
        try {
            $this->indexer->reindex('product');
            self::fail('A failed check must block replacement.');
        } catch (\RunAsRoot\TypeSense\Model\Collection\ApplierFailedException $exception) {
            self::assertStringContainsString('ranking_checks', $exception->getMessage());
        }
        self::assertSame($first, $alias->retrieve()['collection_name']);
        $this->configure('search/block_on_ranking_failure', 0);
        $this->indexer->reindex('product');
        self::assertNotSame($first, $alias->retrieve()['collection_name']);
    }

    private function sampleProduct(): array
    {
        $results = $this->client->collections[$this->alias]->documents->search([
            'q' => '*', 'query_by' => 'name', 'per_page' => 1,
        ]);
        return $results['hits'][0]['document'];
    }
}
