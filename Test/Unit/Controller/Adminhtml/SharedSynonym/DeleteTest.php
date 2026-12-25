<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Controller\Adminhtml\SharedSynonym;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Controller\Adminhtml\SharedSynonym\Delete;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;

final class DeleteTest extends TestCase
{
    public function test_deletes_the_synonym_once_it_left_typesense(): void
    {
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addSuccessMessage');

        $this->delete([], 1, $messages);
    }

    public function test_keeps_the_synonym_when_a_collection_could_not_be_updated(): void
    {
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage');

        $this->delete(['product_de' => 'timed out'], 0, $messages);
    }

    /**
     * @param array<string, string> $failures
     */
    private function delete(array $failures, int $deletions, ManagerInterface $messages): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturn('7');
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        $context->method('getMessageManager')->willReturn($messages);

        $synonym = $this->createStub(SharedSynonymInterface::class);
        $repository = $this->createMock(SharedSynonymRepositoryInterface::class);
        $repository->expects(self::once())->method('getById')->with(7)->willReturn($synonym);
        $repository->expects(self::exactly($deletions))->method('delete')->with($synonym);
        $publisher = $this->createStub(SharedSynonymPublisher::class);
        $publisher->method('withdraw')->willReturn($failures);

        (new Delete($context, $repository, $this->createStub(SynonymTargetResolver::class), $publisher))->execute();
    }
}
