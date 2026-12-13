<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\ViewModel\Adminhtml;

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\ViewModel\Adminhtml\SynonymViewModel;

final class SynonymViewModelTest extends TestCase
{
    private function createSubject(
        SynonymRepositoryInterface $repository,
        ?TypeSenseClientFactoryInterface $clientFactory = null,
        ?LoggerInterface $logger = null,
    ): SynonymViewModel {
        return new SynonymViewModel(
            $clientFactory ?? $this->createStub(TypeSenseClientFactoryInterface::class),
            $repository,
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    public function test_get_synonyms_lists_persisted_synonyms_of_the_alias(): void
    {
        $repository = $this->createMock(SynonymRepositoryInterface::class);
        $repository->method('getByCollection')
            ->with('rar_product_de')
            ->willReturn([
                $this->synonym('syn_1', 'multi', null, ['phone', 'mobile', 'cell']),
                $this->synonym('syn_2', 'one-way', 'smartphone', ['phone', 'mobile']),
            ]);
        $clientFactory = $this->createMock(TypeSenseClientFactoryInterface::class);
        $clientFactory->expects(self::never())->method('create');

        $sut = $this->createSubject($repository, $clientFactory);
        $result = $sut->getSynonyms('rar_product_de_v3');

        self::assertSame(
            [
                ['id' => 'syn_1', 'synonyms' => ['phone', 'mobile', 'cell']],
                ['id' => 'syn_2', 'synonyms' => ['phone', 'mobile'], 'root' => 'smartphone'],
            ],
            $result,
        );
    }

    public function test_get_synonyms_returns_empty_array_on_exception(): void
    {
        $repository = $this->createStub(SynonymRepositoryInterface::class);
        $repository->method('getByCollection')->willThrowException(new \Exception('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $sut = $this->createSubject(repository: $repository, logger: $logger);

        self::assertSame([], $sut->getSynonyms('rar_product_de'));
    }

    private function synonym(string $id, string $type, ?string $root, array $words): SynonymInterface&Stub
    {
        $synonym = $this->createStub(SynonymInterface::class);
        $synonym->method('getTypesenseId')->willReturn($id);
        $synonym->method('getType')->willReturn($type);
        $synonym->method('getRoot')->willReturn($root);
        $synonym->method('getSynonyms')->willReturn($words);

        return $synonym;
    }
}
