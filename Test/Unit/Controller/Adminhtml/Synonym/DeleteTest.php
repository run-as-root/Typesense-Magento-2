<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Controller\Adminhtml\Synonym;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Controller\Adminhtml\Synonym\Delete;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTarget;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;
use Typesense\Client;
use Typesense\Collection;
use Typesense\Collections;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Synonym;
use Typesense\Synonyms;

final class DeleteTest extends TestCase
{
    private SynonymRepositoryInterface&MockObject $repository;
    private Synonym&Stub $remoteSynonym;
    private SharedSynonymPublisher&Stub $publisher;
    private Delete $sut;

    private function setUpFixture(
        ?ManagerInterface $messageManager = null,
        (Synonym&Stub)|null $remoteSynonym = null,
        (SharedSynonymPublisher&Stub)|null $publisher = null,
    ): void {
        $request = $this->createStub(RequestInterface::class);
        $params = ['collection' => 'rar_product_de_v4', 'synonym_id' => 'syn_1'];
        $request->method('getParam')->willReturnCallback(
            static fn(string $key, $default = null) => $params[$key] ?? $default,
        );

        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $redirectFactory->method('create')->willReturn($redirect);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        $context->method('getMessageManager')
            ->willReturn($messageManager ?? $this->createStub(ManagerInterface::class));

        $this->remoteSynonym = $remoteSynonym ?? $this->createStub(Synonym::class);
        $synonyms = $this->createMock(Synonyms::class);
        $synonyms->method('offsetGet')->with('syn_1')->willReturn($this->remoteSynonym);
        $collection = $this->createStub(Collection::class);
        $collection->synonyms = $synonyms;
        $collections = $this->createMock(Collections::class);
        $collections->method('offsetGet')->with('rar_product_de')->willReturn($collection);
        $client = $this->createStub(Client::class);
        $client->collections = $collections;
        $clientFactory = $this->createStub(TypeSenseClientFactoryInterface::class);
        $clientFactory->method('create')->willReturn($client);

        $this->repository = $this->createMock(SynonymRepositoryInterface::class);
        $targetResolver = $this->createStub(SynonymTargetResolver::class);
        $targetResolver->method('getAll')->willReturn([
            new SynonymTarget('product', 2, 1, 'rar_product_at'),
            new SynonymTarget('product', 3, 1, 'rar_product_de'),
        ]);
        $this->publisher = $publisher ?? $this->createStub(SharedSynonymPublisher::class);

        $this->sut = new Delete(
            $context,
            $this->repository,
            $clientFactory,
            $this->createStub(LoggerInterface::class),
            $targetResolver,
            $this->publisher,
        );
    }

    public function test_a_shared_synonym_with_the_id_applies_again(): void
    {
        $publisher = $this->createMock(SharedSynonymPublisher::class);
        $this->setUpFixture(publisher: $publisher);
        $this->repository->expects(self::once())
            ->method('getByTypesenseId')
            ->willReturn($this->createStub(SynonymInterface::class));

        $publisher->expects(self::once())
            ->method('restore')
            ->with('syn_1', self::callback(
                static fn (array $targets): bool => count($targets) === 1 && $targets[0]->alias === 'rar_product_de',
            ))
            ->willReturn([]);

        $this->sut->execute();
    }

    public function test_removes_row_and_typesense_synonym_on_the_alias(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $remoteSynonym = $this->createMock(Synonym::class);
        $this->setUpFixture(messageManager: $messageManager, remoteSynonym: $remoteSynonym);

        $stored = $this->createStub(SynonymInterface::class);
        $this->repository->method('getByTypesenseId')->with('rar_product_de', 'syn_1')->willReturn($stored);
        $this->repository->expects(self::once())->method('delete')->with($stored);
        $remoteSynonym->expects(self::once())->method('delete')->willReturn([]);
        $messageManager->expects(self::once())->method('addSuccessMessage');

        $this->sut->execute();
    }

    public function test_missing_typesense_synonym_still_counts_as_deleted(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $this->setUpFixture(messageManager: $messageManager);

        $this->repository->method('getByTypesenseId')->willReturn($this->createStub(SynonymInterface::class));
        $this->repository->expects(self::once())->method('delete');
        $this->remoteSynonym->method('delete')->willThrowException(new ObjectNotFound('not found'));
        $messageManager->expects(self::never())->method('addErrorMessage');
        $messageManager->expects(self::once())->method('addSuccessMessage');

        $this->sut->execute();
    }

    public function test_synonym_missing_from_db_is_still_removed_from_typesense(): void
    {
        $remoteSynonym = $this->createMock(Synonym::class);
        $this->setUpFixture(remoteSynonym: $remoteSynonym);

        $this->repository->method('getByTypesenseId')->willThrowException(new NoSuchEntityException());
        $this->repository->expects(self::never())->method('delete');
        $remoteSynonym->expects(self::once())->method('delete')->willReturn([]);

        $this->sut->execute();
    }

    public function test_typesense_failure_leaves_stored_row_untouched_and_shows_error(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $this->setUpFixture(messageManager: $messageManager);

        $this->repository->method('getByTypesenseId')->willReturn($this->createStub(SynonymInterface::class));
        $this->remoteSynonym->method('delete')->willThrowException(new \RuntimeException('typesense down'));
        $this->repository->expects(self::never())->method('delete');
        $messageManager->expects(self::once())->method('addErrorMessage');
        $messageManager->expects(self::never())->method('addSuccessMessage');

        $this->sut->execute();
    }
}
