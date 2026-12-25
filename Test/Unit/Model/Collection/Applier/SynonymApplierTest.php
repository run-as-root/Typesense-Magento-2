<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Collection\Applier;

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Collection\Applier\SynonymApplier;
use RunAsRoot\TypeSense\Model\Synonym\SynonymPusher;

final class SynonymApplierTest extends TestCase
{
    private CollectionNameResolverInterface&Stub $nameResolver;

    protected function setUp(): void
    {
        $this->nameResolver = $this->createStub(CollectionNameResolverInterface::class);

        $this->nameResolver->method('resolve')->willReturnCallback(
            static fn(string $entityType, string $storeCode): string => "rar_{$entityType}_{$storeCode}",
        );
    }

    private function createSubject(
        SynonymRepositoryInterface $repository,
        SynonymPusher $pusher,
        ?LoggerInterface $logger = null,
        ?SharedSynonymRepositoryInterface $sharedRepository = null,
    ): SynonymApplier {
        return new SynonymApplier(
            $repository,
            $pusher,
            $this->nameResolver,
            $logger ?? $this->createStub(LoggerInterface::class),
            $sharedRepository ?? $this->createStub(SharedSynonymRepositoryInterface::class),
        );
    }

    public function test_pushes_every_persisted_synonym_to_new_collection(): void
    {
        $first = $this->createStub(SynonymInterface::class);
        $second = $this->createStub(SynonymInterface::class);
        $repository = $this->createMock(SynonymRepositoryInterface::class);
        $repository->method('getByCollection')->with('rar_product_de')->willReturn([$first, $second]);

        $pushed = [];
        $pusher = $this->createMock(SynonymPusher::class);
        $pusher->expects(self::exactly(2))
            ->method('push')
            ->willReturnCallback(static function (SynonymInterface $synonym, string $collection) use (&$pushed): void {
                $pushed[] = [$synonym, $collection];
            });

        $sut = $this->createSubject($repository, $pusher);
        $sut->apply('product', 3, 'de', 'rar_product_de_v2');

        self::assertSame([[$first, 'rar_product_de_v2'], [$second, 'rar_product_de_v2']], $pushed);
    }

    public function test_reads_repository_at_apply_time(): void
    {
        $first = $this->createStub(SynonymInterface::class);
        $second = $this->createStub(SynonymInterface::class);
        $repository = $this->createMock(SynonymRepositoryInterface::class);
        $repository->expects(self::exactly(2))
            ->method('getByCollection')
            ->with('rar_product_de')
            ->willReturnOnConsecutiveCalls([$first], [$first, $second]);

        $pushCount = 0;
        $pusher = $this->createStub(SynonymPusher::class);
        $pusher->method('push')->willReturnCallback(static function () use (&$pushCount): void {
            $pushCount++;
        });

        $sut = $this->createSubject($repository, $pusher);
        $sut->apply('product', 3, 'de', 'rar_product_de_v2');
        self::assertSame(1, $pushCount);

        $sut->apply('product', 3, 'de', 'rar_product_de_v3');
        self::assertSame(3, $pushCount);
    }

    public function test_pushes_synonyms_of_non_product_alias_to_its_new_collection(): void
    {
        $synonym = $this->createStub(SynonymInterface::class);
        $repository = $this->createMock(SynonymRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('getByCollection')
            ->with('rar_category_de')
            ->willReturn([$synonym]);

        $pusher = $this->createMock(SynonymPusher::class);
        $pusher->expects(self::once())->method('push')->with($synonym, 'rar_category_de_v2');

        $sut = $this->createSubject($repository, $pusher);
        $sut->apply('category', 3, 'de', 'rar_category_de_v2');
    }

    public function test_failing_push_does_not_stop_remaining_synonyms(): void
    {
        $first = $this->createStub(SynonymInterface::class);
        $first->method('getTypesenseId')->willReturn('syn_1');
        $second = $this->createStub(SynonymInterface::class);
        $repository = $this->createStub(SynonymRepositoryInterface::class);
        $repository->method('getByCollection')->willReturn([$first, $second]);

        $pusher = $this->createMock(SynonymPusher::class);
        $pusher->expects(self::exactly(2))
            ->method('push')
            ->willReturnCallback(static function (SynonymInterface $synonym) use ($first): void {
                if ($synonym === $first) {
                    throw new \RuntimeException('bad synonym');
                }
            });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('syn_1'));

        $this->expectException(\RuntimeException::class);
        $sut = $this->createSubject($repository, $pusher, $logger);
        $sut->apply('product', 3, 'de', 'rar_product_de_v2');
    }

    public function test_shared_synonyms_of_the_entity_type_are_pushed_and_own_ones_take_precedence(): void
    {
        $shared = $this->sharedSynonym('syn_shared', ['product', 'category']);
        $otherEntity = $this->sharedSynonym('syn_category', ['category']);
        $overridden = $this->sharedSynonym('syn_own', ['product']);
        $own = $this->createStub(SynonymInterface::class);
        $own->method('getTypesenseId')->willReturn('syn_own');

        $repository = $this->createStub(SynonymRepositoryInterface::class);
        $repository->method('getByCollection')->willReturn([$own]);
        $sharedRepository = $this->createMock(SharedSynonymRepositoryInterface::class);
        $sharedRepository->expects(self::once())
            ->method('getByStore')
            ->with(3)
            ->willReturn([$shared, $otherEntity, $overridden]);

        $pushed = [];
        $pusher = $this->createStub(SynonymPusher::class);
        $pusher->method('push')->willReturnCallback(static function (SynonymInterface $synonym) use (&$pushed): void {
            $pushed[] = $synonym;
        });

        $this->createSubject($repository, $pusher, sharedRepository: $sharedRepository)
            ->apply('product', 3, 'de', 'rar_product_de_v2');

        self::assertSame([$shared, $own], $pushed);
    }

    /**
     * @param list<string> $entityTypes
     */
    private function sharedSynonym(string $typesenseId, array $entityTypes): SharedSynonymInterface
    {
        $synonym = $this->createStub(SharedSynonymInterface::class);
        $synonym->method('getTypesenseId')->willReturn($typesenseId);
        $synonym->method('getEntityTypes')->willReturn($entityTypes);

        return $synonym;
    }
}
