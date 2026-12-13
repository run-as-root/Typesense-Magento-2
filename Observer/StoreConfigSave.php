<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Collection\Applier\QueryMerchandisingApplier;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Conversation\ConversationModelManager;

class StoreConfigSave implements ObserverInterface
{
    public function __construct(
        private readonly ConversationModelManager $conversationModelManager,
        private readonly StoreManagerInterface $stores,
        private readonly TypeSenseConfigInterface $config,
        private readonly CollectionNameResolverInterface $collections,
        private readonly QueryMerchandisingApplier $queries,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $store = $event->getData('store');
        $website = $event->getData('website');
        $stores = match (true) {
            (bool) $store => [$this->stores->getStore($store)],
            (bool) $website => $this->stores->getWebsite($website)->getStores(),
            default => $this->stores->getStores(),
        };
        $refreshQueries = in_array(
            'run_as_root_typesense/merchandising/query_merchandiser_enabled',
            (array) $event->getData('changed_paths'),
            true,
        );

        foreach ($stores as $view) {
            $id = (int) $view->getId();
            if (!$id || $this->config->getHost($id) === '') {
                continue;
            }

            $this->conversationModelManager->sync($id);
            if ($refreshQueries && $this->config->isEnabled($id)) {
                $code = (string) $view->getCode();
                $this->queries->apply('product', $id, $code, $this->collections->resolve('product', $code, $id));
            }
        }
    }
}
