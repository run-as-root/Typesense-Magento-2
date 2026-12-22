<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Client;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Client\IndexingClientFactory;
use RunAsRoot\TypeSense\Model\Client\TypeSenseClientFactory;
use RunAsRoot\TypeSense\Model\Collection\Applier\RankingCheckApplier;
use RunAsRoot\TypeSense\Model\Curation\OverrideManager;
use RunAsRoot\TypeSense\Model\Synonym\SynonymPusher;
use Typesense\Client;

final class IndexingClientFactoryTest extends TestCase
{
    public function test_creates_the_indexing_client_of_the_store_view(): void
    {
        $indexingClient = $this->createStub(Client::class);
        $clientFactory = $this->createMock(TypeSenseClientFactory::class);
        $clientFactory->expects(self::once())->method('createForIndexing')->with(3)->willReturn($indexingClient);
        $clientFactory->expects(self::never())->method('create');

        self::assertSame($indexingClient, (new IndexingClientFactory($clientFactory))->create(3));
    }

    /**
     * A rebuild writes synonyms and merchandising rules to the new collection and runs its ranking checks before
     * it switches the alias, while Typesense indexes the batches of other store views.
     *
     * @dataProvider classesThatARebuildCallsBeforeTheAliasSwitch
     */
    #[DataProvider('classesThatARebuildCallsBeforeTheAliasSwitch')]
    public function test_di_gives_the_indexing_client_to(string $class, string $argument): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../../etc/di.xml');
        self::assertNotFalse($xml);

        $configured = $xml->xpath("/config/type[@name='{$class}']/arguments/argument[@name='{$argument}']");

        self::assertCount(1, $configured);
        self::assertSame(IndexingClientFactory::class, trim((string) $configured[0]));
    }

    /** @return array<string, array{class-string, string}> */
    public static function classesThatARebuildCallsBeforeTheAliasSwitch(): array
    {
        return [
            'synonyms' => [SynonymPusher::class, 'clientFactory'],
            'merchandising rules' => [OverrideManager::class, 'clientFactory'],
            'ranking checks' => [RankingCheckApplier::class, 'clients'],
        ];
    }
}
