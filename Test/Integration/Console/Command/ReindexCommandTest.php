<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Integration\Console\Command;

use RunAsRoot\TypeSense\Console\Command\CollectionListCommand;
use RunAsRoot\TypeSense\Console\Command\ReindexCommand;
use RunAsRoot\TypeSense\Test\Integration\MagentoTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** @group integration */
final class ReindexCommandTest extends MagentoTestCase
{
    public function test_reindex_command_creates_collections(): void
    {
        $command = new CommandTester($this->objects->get(ReindexCommand::class));
        self::assertSame(0, $command->execute(['--entity' => 'product']), $command->getDisplay());
        self::assertGreaterThan(0, $this->client->collections[$this->alias]->retrieve()['num_documents']);
    }

    public function test_collection_list_command_shows_created_collections(): void
    {
        $this->indexer->reindex('product');
        $command = new CommandTester($this->objects->get(CollectionListCommand::class));
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString($this->alias, $command->getDisplay());
    }
}
