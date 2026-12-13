<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Controller\Adminhtml\QueryMerchandiser;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Ui\Component\MassAction\Filter;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Merchandising\DeleteQueryRule;
use RunAsRoot\TypeSense\Model\ResourceModel\QueryMerchandising\CollectionFactory;

class MassDelete extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'RunAsRoot_TypeSense::query_merchandiser';

    public function __construct(
        Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collections,
        private readonly DeleteQueryRule $deleteRule,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $count = 0;
        try {
            $rules = $this->filter->getCollection($this->collections->create());
            foreach ($rules as $rule) {
                $this->deleteRule->execute($rule);
                ++$count;
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not delete query merchandising rules', ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('Some query rules could not be deleted.'));
        }
        if ($count) {
            $this->messageManager->addSuccessMessage(__('Deleted %1 query rule(s).', $count));
        }

        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
