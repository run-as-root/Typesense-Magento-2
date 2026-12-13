<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Controller\Adminhtml\QueryMerchandiser;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\QueryMerchandisingRepositoryInterface;
use RunAsRoot\TypeSense\Model\Merchandising\DeleteQueryRule;

class Delete extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'RunAsRoot_TypeSense::query_merchandiser';

    public function __construct(
        Context $context,
        private readonly QueryMerchandisingRepositoryInterface $repository,
        private readonly DeleteQueryRule $deleteRule,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $id = (int) $this->getRequest()->getParam('id');
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('*/*/index');

        if (!$id) {
            $this->messageManager->addErrorMessage(__('Invalid query merchandiser ID.'));

            return $redirect;
        }

        try {
            $this->deleteRule->execute($this->repository->getById($id));
            $this->messageManager->addSuccessMessage(__('The query merchandiser has been deleted.'));
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(__('This query merchandiser no longer exists.'));
        } catch (\Throwable $e) {
            $this->logger->error('QueryMerchandiser Delete error: ' . $e->getMessage(), ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('An error occurred while deleting: %1', $e->getMessage()));
        }

        return $redirect;
    }
}
