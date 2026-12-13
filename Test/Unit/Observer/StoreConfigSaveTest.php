<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Collection\Applier\QueryMerchandisingApplier;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Conversation\ConversationModelManager;
use RunAsRoot\TypeSense\Observer\StoreConfigSave;

final class StoreConfigSaveTest extends TestCase
{
    public function test_store_save_updates_only_its_model_and_reconciles_its_own_query_rules(): void
    {
        $stores = $this->createMock(StoreManagerInterface::class);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(5);
        $store->method('getCode')->willReturn('fr');
        $stores->expects(self::once())->method('getStore')->with('fr')->willReturn($store);
        $stores->expects(self::never())->method('getStores');
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getHost')->with(5)->willReturn('search');
        $config->method('isEnabled')->with(5)->willReturn(true);
        $models = $this->createMock(ConversationModelManager::class);
        $models->expects(self::once())->method('sync')->with(5);
        $names = $this->createMock(CollectionNameResolverInterface::class);
        $names->method('resolve')->with('product', 'fr', 5)->willReturn('products_fr');
        $queries = $this->createMock(QueryMerchandisingApplier::class);
        $queries->expects(self::once())->method('apply')->with('product', 5, 'fr', 'products_fr');
        $event = new Event([
            'store' => 'fr',
            'website' => 'europe',
            'changed_paths' => ['run_as_root_typesense/merchandising/query_merchandiser_enabled'],
        ]);
        (new StoreConfigSave($models, $stores, $config, $names, $queries))->execute(new Observer(['event' => $event]));
    }

    public function test_website_save_only_visits_that_websites_stores(): void
    {
        $stores = $this->createMock(StoreManagerInterface::class);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(8);
        $website = $this->createMock(Website::class);
        $website->method('getStores')->willReturn([$store]);
        $stores->method('getWebsite')->with('uk')->willReturn($website);
        $stores->expects(self::never())->method('getStores');
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getHost')->with(8)->willReturn('search');
        $models = $this->createMock(ConversationModelManager::class);
        $models->expects(self::once())->method('sync')->with(8);
        $queries = $this->createMock(QueryMerchandisingApplier::class);
        $queries->expects(self::never())->method('apply');
        $listener = new StoreConfigSave(
            $models,
            $stores,
            $config,
            $this->createMock(CollectionNameResolverInterface::class),
            $queries,
        );
        $listener->execute(new Observer(['event' => new Event(['website' => 'uk'])]));
    }
}
