<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Synonym;

use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Model\Synonym\CollectionSynonymImporter;
use RunAsRoot\TypeSense\Model\Synonym\Synonym;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymPusher;
use Typesense\Client;
use Typesense\Collection;
use Typesense\Collections;
use Typesense\Synonyms;

final class CollectionSynonymImporterTest extends TestCase
{
    private Synonyms&MockObject $sourceSynonyms;
    private SynonymPusher&MockObject $pusher;
    /** @var array<string, SynonymInterface> stored synonyms by "<collection>|<typesense id>" */
    private array $stored = [];
    /** @var list<SynonymInterface> */
    private array $saved = [];
    private CollectionSynonymImporter $sut;

    protected function setUp(): void
    {
        $this->sourceSynonyms = $this->createMock(Synonyms::class);
        $collection = $this->createMock(Collection::class);
        $collection->synonyms = $this->sourceSynonyms;
        $collections = $this->createMock(Collections::class);
        $collections->method('offsetGet')->with('shop_de-products')->willReturn($collection);
        $client = $this->createMock(Client::class);
        $client->collections = $collections;
        $clientFactory = $this->createMock(TypeSenseClientFactoryInterface::class);
        $clientFactory->method('create')->willReturn($client);

        $repository = $this->createMock(SynonymRepositoryInterface::class);
        $repository->method('getByTypesenseId')->willReturnCallback(
            function (string $collectionName, string $typesenseId): SynonymInterface {
                return $this->stored[$collectionName . '|' . $typesenseId]
                    ?? throw new NoSuchEntityException(__('missing'));
            },
        );
        $repository->method('save')->willReturnCallback(function (SynonymInterface $synonym): SynonymInterface {
            $this->saved[] = $synonym;
            $this->stored[$synonym->getCollectionName() . '|' . $synonym->getTypesenseId()] = $synonym;

            return $synonym;
        });

        $factory = $this->createMock(SynonymFactory::class);
        $factory->method('create')->willReturnCallback(
            fn (): Synonym => $this->getMockBuilder(Synonym::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getId'])
                ->getMock(),
        );
        $this->pusher = $this->createMock(SynonymPusher::class);

        $this->sut = new CollectionSynonymImporter(
            $clientFactory,
            $repository,
            $factory,
            $this->pusher,
            $this->createMock(LoggerInterface::class),
        );
    }

    public function test_multi_way_synonym_is_saved_and_pushed(): void
    {
        $this->sourceSynonyms->method('retrieve')->willReturn([
            'synonyms' => [['id' => 'tv', 'synonyms' => [' tv ', 'television']]],
        ]);
        $pushed = [];
        $this->pusher->expects(self::once())
            ->method('push')
            ->willReturnCallback(static function (SynonymInterface $synonym, string $collection) use (&$pushed): void {
                $pushed[] = [$synonym->getTypesenseId(), $collection];
            });

        $result = $this->sut->import('shop_de-products', 'rar_product_de', false);

        self::assertSame(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'failed' => 0], $result);
        self::assertCount(1, $this->saved);
        self::assertSame(SynonymInterface::TYPE_MULTI, $this->saved[0]->getType());
        self::assertNull($this->saved[0]->getRoot());
        self::assertSame(['tv', 'television'], $this->saved[0]->getSynonyms());
        self::assertSame('rar_product_de', $this->saved[0]->getCollectionName());
        self::assertSame([['tv', 'rar_product_de']], $pushed);
    }

    public function test_one_way_synonym_keeps_its_root(): void
    {
        $this->sourceSynonyms->method('retrieve')->willReturn([
            'synonyms' => [['id' => 'phone', 'root' => 'smartphone', 'synonyms' => ['phone', 'mobile']]],
        ]);

        $result = $this->sut->import('shop_de-products', 'rar_product_de', false);

        self::assertSame(1, $result['created']);
        self::assertSame(SynonymInterface::TYPE_ONE_WAY, $this->saved[0]->getType());
        self::assertSame('smartphone', $this->saved[0]->getRoot());
        self::assertSame(['phone', 'mobile'], $this->saved[0]->getSynonyms());
    }

    public function test_unchanged_synonym_is_not_saved_again(): void
    {
        $this->sourceSynonyms->method('retrieve')->willReturn([
            'synonyms' => [['id' => 'tv', 'synonyms' => ['tv', 'television']]],
        ]);
        $this->pusher->expects(self::once())->method('push');

        $first = $this->sut->import('shop_de-products', 'rar_product_de', false);
        $second = $this->sut->import('shop_de-products', 'rar_product_de', false);

        self::assertSame(1, $first['created']);
        self::assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 1, 'failed' => 0], $second);
        self::assertCount(1, $this->saved);
    }

    public function test_changed_synonym_is_updated(): void
    {
        $this->sourceSynonyms->method('retrieve')->willReturnOnConsecutiveCalls(
            ['synonyms' => [['id' => 'tv', 'synonyms' => ['tv', 'television']]]],
            ['synonyms' => [['id' => 'tv', 'synonyms' => ['tv', 'television', 'telly']]]],
        );

        $this->sut->import('shop_de-products', 'rar_product_de', false);
        $result = $this->sut->import('shop_de-products', 'rar_product_de', false);

        self::assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 0, 'failed' => 0], $result);
        self::assertSame(['tv', 'television', 'telly'], $this->stored['rar_product_de|tv']->getSynonyms());
    }

    public function test_dry_run_saves_and_pushes_nothing(): void
    {
        $this->sourceSynonyms->method('retrieve')->willReturn([
            'synonyms' => [['id' => 'tv', 'synonyms' => ['tv', 'television']]],
        ]);
        $this->pusher->expects(self::never())->method('push');

        $result = $this->sut->import('shop_de-products', 'rar_product_de', true);

        self::assertSame(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'failed' => 0], $result);
        self::assertSame([], $this->saved);
    }

    public function test_failed_push_is_counted(): void
    {
        $this->sourceSynonyms->method('retrieve')->willReturn([
            'synonyms' => [['id' => 'tv', 'synonyms' => ['tv', 'television']]],
        ]);
        $this->pusher->method('push')->willThrowException(new \RuntimeException('no collection'));

        $result = $this->sut->import('shop_de-products', 'rar_product_de', false);

        self::assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 1], $result);
    }

    public function test_synonym_whose_push_failed_is_retried_on_the_next_run(): void
    {
        $this->sourceSynonyms->method('retrieve')->willReturn([
            'synonyms' => [['id' => 'tv', 'synonyms' => ['tv', 'television']]],
        ]);
        $this->pusher->expects(self::exactly(2))
            ->method('push')
            ->willReturnOnConsecutiveCalls(
                self::throwException(new \RuntimeException('no collection')),
                null,
            );

        $first = $this->sut->import('shop_de-products', 'rar_product_de', false);
        $second = $this->sut->import('shop_de-products', 'rar_product_de', false);

        self::assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 1], $first);
        self::assertSame(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'failed' => 0], $second);
        self::assertCount(1, $this->saved);
    }
}
