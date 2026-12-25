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

        $this->delete([], [], 1, $messages);
    }

    public function test_keeps_the_synonym_when_a_collection_could_not_be_updated(): void
    {
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage');

        $failures = ['product_de' => 'timed out'];
        $this->delete($failures, $failures, 0, $messages);
    }

    public function test_a_failure_outside_the_scope_does_not_prevent_deleting(): void
    {
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addSuccessMessage');
        $messages->expects(self::once())->method('addWarningMessage');

        $this->delete(['product_loewen' => 'timed out'], [], 1, $messages);
    }

    /**
     * @param array<string, string> $failures
     * @param array<string, string> $failuresInScope
     */
    private function delete(array $failures, array $failuresInScope, int $deletions, ManagerInterface $messages): void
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

        $resolver = $this->createStub(SynonymTargetResolver::class);
        $resolver->method('filterInScope')->willReturn($failuresInScope);

        (new Delete($context, $repository, $resolver, $publisher))->execute();
    }
}
