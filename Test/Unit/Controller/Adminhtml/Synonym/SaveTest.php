<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Controller\Adminhtml\Synonym;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Controller\Adminhtml\Synonym\Save;
use RunAsRoot\TypeSense\Model\Synonym\Synonym;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymPusher;

final class SaveTest extends TestCase
{
    private SynonymRepositoryInterface&Stub $repository;
    private SynonymPusher&MockObject $pusher;
    private Synonym&Stub $synonym;
    private Save $sut;

    /** @var array<string, mixed> */
    private array $params = [];

    private function setUpFixture(
        ?ManagerInterface $messageManager = null,
        (SynonymRepositoryInterface&Stub)|null $repository = null,
        (Synonym&Stub)|null $synonym = null,
    ): void {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn(string $key, $default = null) => $this->params[$key] ?? $default,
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

        $this->repository = $repository ?? $this->createStub(SynonymRepositoryInterface::class);
        $synonymFactory = $this->createStub(SynonymFactory::class);
        $this->pusher = $this->createMock(SynonymPusher::class);

        $this->synonym = $synonym ?? $this->createStub(Synonym::class);
        $this->synonym->method('getTypesenseId')->willReturn('syn_1');
        $synonymFactory->method('create')->willReturn($this->synonym);

        $this->sut = new Save(
            $context,
            $this->repository,
            $synonymFactory,
            $this->pusher,
            $this->createStub(LoggerInterface::class),
        );
    }

    public function test_persists_against_alias_then_pushes_to_alias(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $repository = $this->createMock(SynonymRepositoryInterface::class);
        $synonym = $this->createMock(Synonym::class);
        $this->setUpFixture(messageManager: $messageManager, repository: $repository, synonym: $synonym);

        $this->params = [
            'collection' => 'rar_product_de_v4',
            'type' => 'one-way',
            'root' => 'smartphone',
            'synonyms' => 'phone, mobile , ',
        ];

        $synonym->expects(self::once())->method('setCollectionName')->with('rar_product_de')->willReturnSelf();
        $synonym->expects(self::once())
            ->method('setTypesenseId')
            ->with(self::matchesRegularExpression('/^syn_[0-9a-f]{12}$/'))
            ->willReturnSelf();
        $synonym->expects(self::once())->method('setType')->with('one-way')->willReturnSelf();
        $synonym->expects(self::once())->method('setRoot')->with('smartphone')->willReturnSelf();
        $synonym->expects(self::once())->method('setSynonyms')->with(['phone', 'mobile'])->willReturnSelf();

        $calls = [];
        $repository->expects(self::once())
            ->method('save')
            ->with($synonym)
            ->willReturnCallback(static function () use (&$calls, $synonym) {
                $calls[] = 'save';

                return $synonym;
            });
        $this->pusher->expects(self::once())
            ->method('push')
            ->with($synonym, 'rar_product_de')
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'push';
            });
        $messageManager->expects(self::once())->method('addSuccessMessage');

        $this->sut->execute();

        self::assertSame(['save', 'push'], $calls);
    }

    public function test_multi_way_synonym_is_stored_without_root(): void
    {
        $synonym = $this->createMock(Synonym::class);
        $this->setUpFixture(synonym: $synonym);

        $this->params = ['collection' => 'rar_product_de', 'type' => 'multi', 'root' => 'x', 'synonyms' => 'tv,television'];

        $synonym->method('setCollectionName')->willReturnSelf();
        $synonym->method('setTypesenseId')->willReturnSelf();
        $synonym->expects(self::once())->method('setType')->with('multi')->willReturnSelf();
        $synonym->expects(self::once())->method('setRoot')->with(null)->willReturnSelf();
        $synonym->method('setSynonyms')->willReturnSelf();
        $this->repository->method('save')->willReturn($synonym);

        $this->pusher->expects(self::once())->method('push')->with($synonym, 'rar_product_de');

        $this->sut->execute();
    }

    public function test_does_not_push_when_persisting_fails(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $this->setUpFixture(messageManager: $messageManager);

        $this->params = ['collection' => 'rar_product_de', 'type' => 'multi', 'synonyms' => 'tv,television'];

        $this->synonym->method('setCollectionName')->willReturnSelf();
        $this->synonym->method('setTypesenseId')->willReturnSelf();
        $this->synonym->method('setType')->willReturnSelf();
        $this->synonym->method('setRoot')->willReturnSelf();
        $this->synonym->method('setSynonyms')->willReturnSelf();
        $this->repository->method('save')->willThrowException(new CouldNotSaveException(__('db down')));

        $this->pusher->expects(self::never())->method('push');
        $messageManager->expects(self::once())->method('addErrorMessage');

        $this->sut->execute();
    }

    public function test_rejects_empty_synonym_list_without_persisting(): void
    {
        $repository = $this->createMock(SynonymRepositoryInterface::class);
        $this->setUpFixture(repository: $repository);

        $this->params = ['collection' => 'rar_product_de', 'type' => 'multi', 'synonyms' => ' , '];

        $repository->expects(self::never())->method('save');
        $this->pusher->expects(self::never())->method('push');

        $this->sut->execute();
    }
}
