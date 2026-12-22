<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Collection;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Client\TypeSenseClientFactory;
use RunAsRoot\TypeSense\Model\Collection\AliasManager;
use Typesense\Alias;
use Typesense\Aliases;
use Typesense\Client;
use Typesense\Exceptions\ObjectNotFound;

/**
 * A rebuild reads and switches the alias while Typesense indexes the batches of other store views, so these
 * requests go through the indexing client and its timeout.
 */
final class AliasManagerTest extends TestCase
{
    public function test_points_the_alias_at_the_collection(): void
    {
        $aliases = $this->createMock(Aliases::class);
        $aliases->expects(self::once())
            ->method('upsert')
            ->with('rar_product_de', ['collection_name' => 'rar_product_de_v2'])
            ->willReturn(['name' => 'rar_product_de', 'collection_name' => 'rar_product_de_v2']);

        $alias = $this->createSubject($aliases)->upsertAlias('rar_product_de', 'rar_product_de_v2', 3);

        self::assertSame('rar_product_de_v2', $alias['collection_name']);
    }

    public function test_lists_the_aliases(): void
    {
        $aliases = $this->createStub(Aliases::class);
        $aliases->method('retrieve')->willReturn(['aliases' => [['name' => 'rar_product_de']]]);

        self::assertSame(['aliases' => [['name' => 'rar_product_de']]], $this->createSubject($aliases)->listAliases(3));
    }

    public function test_reads_an_alias(): void
    {
        $alias = $this->createStub(Alias::class);
        $alias->method('retrieve')->willReturn(['collection_name' => 'rar_product_de_v2']);
        $subject = $this->createSubject($this->aliasesWith('rar_product_de', $alias));

        self::assertSame(['collection_name' => 'rar_product_de_v2'], $subject->getAlias('rar_product_de', 3));
    }

    public function test_deletes_an_alias(): void
    {
        $alias = $this->createMock(Alias::class);
        $alias->expects(self::once())->method('delete')->willReturn(['name' => 'rar_product_de']);
        $subject = $this->createSubject($this->aliasesWith('rar_product_de', $alias));

        self::assertSame(['name' => 'rar_product_de'], $subject->deleteAlias('rar_product_de', 3));
    }

    public function test_an_alias_that_typesense_does_not_know_does_not_exist(): void
    {
        $alias = $this->createStub(Alias::class);
        $alias->method('retrieve')->willThrowException(new ObjectNotFound('not found'));
        $subject = $this->createSubject($this->aliasesWith('rar_product_fr', $alias));

        self::assertFalse($subject->aliasExists('rar_product_fr', 3));
    }

    private function createSubject(Aliases $aliases): AliasManager
    {
        $client = $this->createStub(Client::class);
        $client->aliases = $aliases;

        $clientFactory = $this->createMock(TypeSenseClientFactory::class);
        $clientFactory->expects(self::once())->method('createForIndexing')->with(3)->willReturn($client);
        $clientFactory->expects(self::never())->method('create');

        return new AliasManager($clientFactory, $this->createStub(LoggerInterface::class));
    }

    private function aliasesWith(string $name, Alias $alias): Aliases
    {
        $aliases = $this->createStub(Aliases::class);
        $aliases->method('offsetGet')->willReturnMap([[$name, $alias]]);

        return $aliases;
    }
}
