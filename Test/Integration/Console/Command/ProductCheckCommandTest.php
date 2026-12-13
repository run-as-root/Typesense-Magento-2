<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Integration\Console\Command;

use RunAsRoot\TypeSense\Console\Command\ProductCheckCommand;
use RunAsRoot\TypeSense\Test\Integration\MagentoTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** @group integration */
final class ProductCheckCommandTest extends MagentoTestCase
{
    public function test_repair_is_explicit_store_scoped_and_verifies_the_write(): void
    {
        $this->indexer->reindex('product');
        $collection = $this->client->collections[$this->alias];
        $hits = $collection->documents->search(['q' => '*', 'query_by' => 'name', 'per_page' => 2])['hits'];
        $first = $hits[0]['document'];
        $second = $hits[1]['document'];
        $collection->documents[$first['id']]->update(['name' => 'Stale product']);
        $collection->documents[$second['id']]->delete();
        $collection->documents->create(['id' => '999999999'] + $first);

        $command = new CommandTester($this->objects->get(ProductCheckCommand::class));
        $args = ['--sku' => [$first['sku']], '--id' => [$second['id'], '999999999']];
        self::assertSame(1, $command->execute($args));
        self::assertStringContainsString('changed name', $command->getDisplay());
        self::assertStringContainsString('missing', $command->getDisplay());
        self::assertStringContainsString('999999999 · obsolete', $command->getDisplay());
        self::assertSame(1, $command->execute($args + ['--repair' => true]));
        self::assertSame('Stale product', $collection->documents[$first['id']]->retrieve()['name']);

        self::assertSame(0, $command->execute($args + ['--repair' => true, '--store' => $this->storeCode]), $command->getDisplay());
        self::assertStringContainsString('3 checked, 0 differences remaining', $command->getDisplay());
        self::assertSame($first['name'], $collection->documents[$first['id']]->retrieve()['name']);
        self::assertSame($second['sku'], $collection->documents[$second['id']]->retrieve()['sku']);
    }
}
