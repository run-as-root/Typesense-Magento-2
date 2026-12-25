<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Controller\Adminhtml\SharedSynonym;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;

class Delete extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'RunAsRoot_TypeSense::synonyms';

    public function __construct(
        Context $context,
        private readonly SharedSynonymRepositoryInterface $repository,
        private readonly SynonymTargetResolver $targetResolver,
        private readonly SharedSynonymPublisher $publisher,
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('*/synonym/index');

        try {
            $synonym = $this->repository->getById((int) $this->getRequest()->getParam('id'));
            // Typesense first: after a failure the synonym is still listed and the delete can be repeated.
            $failures = $this->publisher->withdraw($synonym->getTypesenseId(), $this->targetResolver->getAll());
            $failuresInScope = $this->targetResolver->filterInScope($synonym, $failures);
            if ($failuresInScope !== []) {
                $this->messageManager->addErrorMessage(__(
                    'The synonym was not deleted, because these collections could not be updated: %1. (%2)',
                    implode(', ', array_keys($failuresInScope)),
                    implode('; ', array_unique($failuresInScope)),
                ));

                return $redirect;
            }

            $this->repository->delete($synonym);
            $this->messageManager->addSuccessMessage(__('The synonym has been deleted.'));
            if ($failures !== []) {
                $this->messageManager->addWarningMessage(__(
                    'These collections were not in the scope and could not be checked for the synonym: %1. (%2)',
                    implode(', ', array_keys($failures)),
                    implode('; ', array_unique($failures)),
                ));
            }
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }

        return $redirect;
    }
}
