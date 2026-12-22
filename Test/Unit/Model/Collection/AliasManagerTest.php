<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Collection;

use PHPUnit\Framework\MockObject\MockObject;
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
    private Aliases&MockObject $aliases;
    private AliasManager $subject;

    protected function setUp(): void
    {
        $this->aliases = $this->createMock(Aliases::class);
        $client = $this->createStub(Client::class);
        $client->aliases = $this->aliases;

        $clientFactory = $this->createMock(TypeSenseClientFactory::class);
        $clientFactory->method('createForIndexing')->with(3)->willReturn($client);
        $clientFactory->expects(self::never())->method('create');

        $this->subject = new AliasManager($clientFactory, $this->createStub(LoggerInterface::class));
    }

    public function test_points_the_alias_at_the_collection(): void
    {
        $this->aliases->expects(self::once())
            ->method('upsert')
            ->with('rar_product_de', ['collection_name' => 'rar_product_de_v2'])
            ->willReturn(['name' => 'rar_product_de', 'collection_name' => 'rar_product_de_v2']);

        $alias = $this->subject->upsertAlias('rar_product_de', 'rar_product_de_v2', 3);

        self::assertSame('rar_product_de_v2', $alias['collection_name']);
    }

    public function test_lists_the_aliases(): void
    {
        $this->aliases->method('retrieve')->willReturn(['aliases' => [['name' => 'rar_product_de']]]);

        self::assertSame(['aliases' => [['name' => 'rar_product_de']]], $this->subject->listAliases(3));
    }

    public function test_reads_an_alias(): void
    {
        $this->stubAlias('rar_product_de')->method('retrieve')->willReturn(['collection_name' => 'rar_product_de_v2']);

        self::assertSame(['collection_name' => 'rar_product_de_v2'], $this->subject->getAlias('rar_product_de', 3));
    }

    public function test_deletes_an_alias(): void
    {
        $alias = $this->stubAlias('rar_product_de');
        $alias->expects(self::once())->method('delete')->willReturn(['name' => 'rar_product_de']);

        self::assertSame(['name' => 'rar_product_de'], $this->subject->deleteAlias('rar_product_de', 3));
    }

    public function test_an_alias_that_typesense_does_not_know_does_not_exist(): void
    {
        $this->stubAlias('rar_product_fr')->method('retrieve')->willThrowException(new ObjectNotFound('not found'));

        self::assertFalse($this->subject->aliasExists('rar_product_fr', 3));
    }

    private function stubAlias(string $name): Alias&MockObject
    {
        $alias = $this->createMock(Alias::class);
        $this->aliases->method('offsetGet')->with($name)->willReturn($alias);

        return $alias;
    }
}
