<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Synonym;

use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\SynonymPusher;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTarget;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;
use Typesense\Exceptions\ObjectNotFound;

final class SharedSynonymPublisherTest extends TestCase
{
    private SynonymPusher&Stub $pusher;
    private SharedSynonymInterface&Stub $synonym;
    private SynonymTarget $at;
    private SynonymTarget $de;
    private SynonymTarget $remote;

    /** @var list<SynonymTarget> */
    private array $targets = [];

    /** @var array<string, SynonymInterface> own synonyms by alias */
    private array $own = [];

    /** @var list<string> */
    private array $calls = [];

    private SharedSynonymPublisher $sut;

    protected function setUp(): void
    {
        $this->at = new SynonymTarget('product', 1, 1, 'product_at');
        $this->de = new SynonymTarget('product', 2, 1, 'product_de');
        $this->remote = new SynonymTarget('product', 9, 2, 'product_remote');

        $this->synonym = $this->createStub(SharedSynonymInterface::class);
        $this->synonym->method('getTypesenseId')->willReturn('syn_1');

        $resolver = $this->createStub(SynonymTargetResolver::class);
        $resolver->method('resolve')->willReturnCallback(fn (): array => $this->targets);
        $repository = $this->createStub(SynonymRepositoryInterface::class);
        $repository->method('getByTypesenseId')->willReturnCallback(
            fn (string $alias): SynonymInterface => $this->own[$alias] ?? throw new NoSuchEntityException(),
        );
        $sharedRepository = $this->createStub(SharedSynonymRepositoryInterface::class);
        $sharedRepository->method('getByTypesenseId')->willReturnCallback(
            fn (string $id): SharedSynonymInterface => $id === 'syn_1'
                ? $this->synonym
                : throw new NoSuchEntityException(),
        );
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getHost')->willReturnCallback(static fn (int $id): string => $id === 9 ? 'remote' : 'main');

        $this->pusher = $this->createStub(SynonymPusher::class);
        $this->sut = new SharedSynonymPublisher(
            $resolver,
            $repository,
            $sharedRepository,
            $this->pusher,
            $config,
            $this->createStub(LoggerInterface::class),
        );
    }

    public function test_pushes_to_the_scope_and_removes_from_collections_that_left_it(): void
    {
        $this->recordCalls();
        $this->targets = [$this->at];

        self::assertSame([], $this->sut->publish($this->synonym, [$this->at, $this->de]));
        self::assertSame(['push product_at shared', 'delete product_de'], $this->calls);
    }

    public function test_a_collections_own_synonym_is_kept_and_restored(): void
    {
        $this->recordCalls();
        $this->own = [
            'product_at' => $this->createStub(SynonymInterface::class),
            'product_de' => $this->createStub(SynonymInterface::class),
        ];
        $this->targets = [$this->at];

        $this->sut->publish($this->synonym, [$this->de]);

        self::assertSame(['push product_at own', 'push product_de own'], $this->calls);
    }

    public function test_names_the_collections_whose_own_synonym_applies(): void
    {
        $this->targets = [$this->at, $this->de];
        $this->own = ['product_de' => $this->createStub(SynonymInterface::class)];

        self::assertSame(['product_de'], $this->sut->getOverridingAliases($this->synonym));
    }

    public function test_restore_gives_the_id_back_to_the_stored_synonym(): void
    {
        $this->recordCalls();
        $this->targets = [$this->at, $this->de];
        $this->own = ['product_de' => $this->createStub(SynonymInterface::class)];

        $this->sut->restore('syn_1', [$this->at, $this->de, $this->remote]);
        $this->sut->restore('syn_unknown', [$this->at]);

        self::assertSame(
            ['push product_at shared', 'push product_de own', 'delete product_remote', 'delete product_at'],
            $this->calls,
        );
    }

    public function test_a_rejected_collection_does_not_stop_the_others(): void
    {
        $this->targets = [$this->at, $this->de];
        $this->pusher->method('push')->willReturnCallback(function (SynonymInterface $synonym, string $alias): void {
            $this->calls[] = $alias;
            if ($alias === 'product_at') {
                throw (new ObjectNotFound())->setMessage('Not Found');
            }
        });

        self::assertSame(['product_at' => 'Not Found'], $this->sut->publish($this->synonym));
        self::assertSame(['product_at', 'product_de'], $this->calls);
    }

    public function test_an_unreachable_server_is_asked_once(): void
    {
        $this->targets = [$this->at, $this->de, $this->remote];
        $this->pusher->method('push')->willReturnCallback(function (SynonymInterface $synonym, string $alias): void {
            $this->calls[] = $alias;
            if ($alias !== 'product_remote') {
                throw new \RuntimeException('timed out');
            }
        });

        self::assertSame(
            ['product_at' => 'timed out', 'product_de' => 'timed out'],
            $this->sut->publish($this->synonym),
        );
        self::assertSame(['product_at', 'product_remote'], $this->calls);
    }

    private function recordCalls(): void
    {
        $this->pusher->method('push')->willReturnCallback(function (SynonymInterface $synonym, string $alias): void {
            $this->calls[] = sprintf('push %s %s', $alias, $synonym === $this->synonym ? 'shared' : 'own');
        });
        $this->pusher->method('delete')->willReturnCallback(function (string $id, string $alias): void {
            $this->calls[] = 'delete ' . $alias;
        });
    }
}
