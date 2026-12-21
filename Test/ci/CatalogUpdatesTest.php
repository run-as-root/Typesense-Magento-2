<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\ci;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\State;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfig;
use Magento\Framework\MessageQueue\ConsumerFactory;
use Magento\Framework\MessageQueue\QueueRepository;
use Magento\Framework\Mview\ProcessorInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventorySalesApi\Api\Data\ItemToSellInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\Data\SalesEventInterface;
use Magento\InventorySalesApi\Api\PlaceReservationsForSalesEventInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Model\Indexer\PendingUpdates;
use Typesense\Client;
use Typesense\Exceptions\ObjectNotFound;

/** Mutates the catalog and indexer modes of the disposable store created by mage-os.sh. */
final class CatalogUpdatesTest extends TestCase
{
    private const ALIAS = 'rar_product_default';

    private ObjectManagerInterface $objects;
    private ProductRepositoryInterface $products;
    private Client $client;
    private array $overrides = [];

    protected function setUp(): void
    {
        if (getenv('TYPESENSE_CI_FIXTURE') !== '1' || getcwd() !== '/tmp/store') {
            self::markTestSkipped('Run through Test/ci/mage-os.sh on the disposable fixture only.');
        }

        require_once getcwd() . '/app/bootstrap.php';
        $this->objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $this->objects->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
        $this->objects->get(AreaList::class)->getArea(Area::AREA_ADMINHTML)->load(Area::PART_CONFIG);
        $this->products = $this->objects->get(ProductRepositoryInterface::class);
        $this->client = $this->objects->get(TypeSenseClientFactoryInterface::class)->create(1);
    }

    protected function tearDown(): void
    {
        foreach ($this->overrides as $path) {
            $this->objects->get(WriterInterface::class)->delete($path);
        }
        if ($this->overrides) {
            $this->objects->get(Config::class)->clean();
        }
    }

    #[Group('msi')]
    #[TestWith(['TEST-Blue', false], 'synchronous stock flag')]
    #[TestWith(['TEST-Red', true], 'queued exclusion and restoration')]
    public function testReservationsRefreshTheLiveDocument(string $sku, bool $queuedExclusion): void
    {
        if ($queuedExclusion) {
            $this->enableOptions('queue_enabled', 'exclude_out_of_stock');
        }
        $id = (string) $this->products->get($sku)->getId();
        $target = $this->aliasTarget();
        self::assertTrue($this->document($id)['in_stock']);

        $channel = $this->objects->create(SalesChannelInterface::class);
        $channel->setType(SalesChannelInterface::TYPE_WEBSITE);
        $channel->setCode('base');
        $reservations = $this->objects->get(PlaceReservationsForSalesEventInterface::class);
        $events = [
            SalesEventInterface::EVENT_ORDER_PLACED => -5.0,
            SalesEventInterface::EVENT_ORDER_CANCELED => 5.0,
        ];
        foreach ($events as $type => $qty) {
            $item = $this->objects->create(ItemToSellInterface::class, ['sku' => $sku, 'qty' => $qty]);
            $event = $this->objects->create(SalesEventInterface::class, [
                'type' => $type,
                'objectType' => SalesEventInterface::OBJECT_TYPE_ORDER,
                'objectId' => $id,
            ]);
            $reservations->execute([$item], $channel, $event);
            $this->consumeOne('inventory.reservations.updateSalabilityStatus');
            if ($queuedExclusion) {
                self::assertSame($qty < 0, $this->document($id) !== null, 'The worker has not run yet.');
                $this->consumeOne('typesenseProductPartialReindexConsumer');
            }
            if ($queuedExclusion && $qty < 0) {
                self::assertNull($this->document($id));
            } else {
                self::assertSame($qty > 0, $this->document($id)['in_stock'], $type);
            }
            self::assertSame($target, $this->aliasTarget());
        }
    }

    /** Saves on a source refresh the product directly, so scheduled views need not run first. */
    #[Group('msi')]
    public function testSourceItemChangesRefreshTheLiveDocument(): void
    {
        $this->enableOptions('queue_enabled', 'exclude_out_of_stock');
        $indexers = $this->objects->get(IndexerRegistry::class);
        $productIndexer = $indexers->get('typesense_product');
        $productScheduled = $productIndexer->isScheduled();
        $productIndexer->setScheduled(true);
        $id = (string) $this->products->get('TEST-Blue')->getId();
        $target = $this->aliasTarget();
        // The disposable store has only the default source. The result is keyed by source item ID.
        $sourceItems = array_values($this->objects->get(GetSourceItemsBySkuInterface::class)->execute('TEST-Blue'));
        self::assertCount(1, $sourceItems);
        $sourceItem = $sourceItems[0];
        $quantity = $sourceItem->getQuantity();
        $status = $sourceItem->getStatus();
        $save = $this->objects->get(SourceItemsSaveInterface::class);
        $restored = false;
        try {
            self::assertTrue($this->document($id)['in_stock']);

            $sourceItem->setQuantity(0);
            $sourceItem->setStatus(0);
            $save->execute([$sourceItem]);
            $this->consumeOne('typesenseProductPartialReindexConsumer');
            self::assertNull($this->document($id));

            $sourceItem->setQuantity($quantity);
            $sourceItem->setStatus($status);
            $save->execute([$sourceItem]);
            $restored = true;
            $this->consumeOne('typesenseProductPartialReindexConsumer');
            self::assertTrue($this->document($id)['in_stock']);
        } finally {
            if (!$restored) {
                $sourceItem->setQuantity($quantity);
                $sourceItem->setStatus($status);
                $save->execute([$sourceItem]);
            }
            $productIndexer->setScheduled($productScheduled);
        }
        self::assertSame($target, $this->aliasTarget());
    }

    /** Shops without MSI change stock only through the legacy stock item, so cover it in both setups. */
    #[TestWith([false], 'on save')]
    #[TestWith([true], 'scheduled')]
    public function testStockItemChangesRefreshTheLiveDocument(bool $productScheduled): void
    {
        $indexers = $this->objects->get(IndexerRegistry::class);
        // New installations schedule every indexer. The stock status must exist before an on-save update reads it.
        $stockIndexer = $indexers->get('cataloginventory_stock');
        $stockScheduled = $stockIndexer->isScheduled();
        $stockIndexer->setScheduled($productScheduled);
        $indexers->get('typesense_product')->setScheduled($productScheduled);
        $target = $this->aliasTarget();
        $product = $this->products->save($this->newBag('Stocked ' . ($productScheduled ? 'Later' : 'Now')));
        $id = (string) $product->getId();
        try {
            $this->updateScheduledViews($productScheduled);
            self::assertTrue($this->document($id)['in_stock']);

            foreach ([0 => false, 5 => true] as $qty => $inStock) {
                $product = $this->products->get($product->getSku(), true, null, true);
                $product->setStockData(['qty' => $qty, 'is_in_stock' => (int) $inStock]);
                $this->products->save($product);
                $this->updateScheduledViews($productScheduled);
                self::assertSame($inStock, $this->document($id)['in_stock'], 'qty ' . $qty);
            }
        } finally {
            $this->products->delete($product);
            $this->updateScheduledViews($productScheduled);
            $stockIndexer->setScheduled($stockScheduled);
        }
        self::assertSame($target, $this->aliasTarget());
    }

    public function testProductAndPriceCallbacksPublishOneMessagePerWrite(): void
    {
        $indexers = $this->objects->get(IndexerRegistry::class);
        $indexers->get('catalog_product_price')->setScheduled(false);
        $indexers->get('typesense_product')->setScheduled(false);
        $this->enableOptions('queue_enabled');
        $product = $this->products->get('TEST-Sage');
        $id = (string) $product->getId();
        $product->setName('Queued Bag');
        $this->products->save($product);
        $this->consumeOne('typesenseProductPartialReindexConsumer');
        self::assertSame('Queued Bag', $this->document($id)['name']);

        $this->objects->get(Action::class)->updateAttributes([(int) $id], ['price' => 25], 0);
        $this->consumeOne('typesenseProductPartialReindexConsumer');
        self::assertSame(25.0, (float) $this->document($id)['final_price']);
    }

    public function testAnUpdateDuringARebuildIsNotedAndAppliedOnceTheStoreIsFree(): void
    {
        $indexers = $this->objects->get(IndexerRegistry::class);
        $indexers->get('catalog_product_price')->setScheduled(false);
        $indexers->get('typesense_product')->setScheduled(false);
        $this->enableOptions('queue_enabled');
        $locks = $this->objects->get(LockManagerInterface::class);
        $pendingUpdates = $this->objects->get(PendingUpdates::class);
        $product = $this->products->get('TEST-Sage');
        $id = (string) $product->getId();
        $nameBefore = $this->document($id)['name'];

        self::assertTrue($locks->lock('typesense_rebuild_product_1', 0));
        try {
            $product->setName('Bag After Rebuild');
            $this->products->save($product);
            $this->consumeOne('typesenseProductPartialReindexConsumer');
            self::assertSame($nameBefore, $this->document($id)['name'], 'The store in a rebuild must not be written.');
            $lastId = $pendingUpdates->lastId('product', 1);
            self::assertContains((int) $id, $pendingUpdates->getBatch('product', 1, $lastId, 100));
        } finally {
            $locks->unlock('typesense_rebuild_product_1');
        }

        // A rebuild whose process was stopped leaves its noted updates to the next update of the store view.
        $otherId = (int) $this->products->get('TEST-Blue')->getId();
        $this->objects->get(IndexerOrchestratorInterface::class)->reindex('product', [$otherId]);
        self::assertSame('Bag After Rebuild', $this->document($id)['name']);
        self::assertSame(0, $pendingUpdates->lastId('product', 1));
    }

    public function testARebuildTakesBothLocksAndClearsTheNotedUpdates(): void
    {
        $pendingUpdates = $this->objects->get(PendingUpdates::class);
        $id = (int) $this->products->get('TEST-Sage')->getId();
        $target = $this->aliasTarget();
        $pendingUpdates->add('product', 1, [$id, $id]);

        $this->objects->get(IndexerOrchestratorInterface::class)->reindexStore('product', 1);

        self::assertNotSame($target, $this->aliasTarget());
        self::assertNotNull($this->document((string) $id));
        self::assertSame(0, $pendingUpdates->lastId('product', 1));
    }

    public static function indexerModes(): iterable
    {
        yield 'both on save' => [false, false];
        yield 'only price scheduled' => [false, true];
        yield 'only Typesense scheduled' => [true, false];
        yield 'both scheduled' => [true, true];
    }

    #[DataProvider('indexerModes')]
    public function testProductChangesReachSearch(bool $productScheduled, bool $priceScheduled): void
    {
        $indexers = $this->objects->get(IndexerRegistry::class);
        $indexers->get('catalog_product_price')->setScheduled($priceScheduled);
        $indexers->get('typesense_product')->setScheduled($productScheduled);
        $target = $this->aliasTarget();

        $product = $this->products->save($this->newBag('Original'));
        // Magento's performance fixture generator calls the model directly, bypassing the repository.
        $second = $this->newBag('Second');
        $second->save();
        $id = (string) $product->getId();
        $secondId = (string) $second->getId();
        $ids = [(int) $id, (int) $secondId];
        $this->updateScheduledViews($productScheduled);
        self::assertSame('Original Bag', $this->document($id)['name']);
        self::assertSame('Second Bag', $this->document($secondId)['name']);

        $product->setName('Renamed Bag');
        $this->products->save($product);
        $this->updateScheduledViews($productScheduled);
        self::assertSame('Renamed Bag', $this->document($id)['name']);

        $action = $this->objects->get(Action::class);
        $action->updateAttributes($ids, ['status' => Status::STATUS_DISABLED], 0);
        $this->updateScheduledViews($productScheduled);
        self::assertNull($this->document($id));
        self::assertNull($this->document($secondId));
        $action->updateAttributes($ids, ['status' => Status::STATUS_ENABLED], 0);
        $this->updateScheduledViews($productScheduled);
        self::assertSame('Renamed Bag', $this->document($id)['name']);
        self::assertSame('Second Bag', $this->document($secondId)['name']);

        $this->products->delete($product);
        $second->delete();
        $this->updateScheduledViews($productScheduled);
        self::assertNull($this->document($id));
        self::assertNull($this->document($secondId));
        self::assertSame($target, $this->aliasTarget());
    }

    private function newBag(string $name): Product
    {
        $product = $this->objects->create(Product::class);
        $sku = 'TEST-' . $name . '-' . str_replace(' ', '-', $this->dataName());
        $product->setAttributeSetId($product->getDefaultAttributeSetId())
            ->setTypeId('simple')->setSku($sku)->setName($name . ' Bag')
            ->setWebsiteIds([1])->setPrice(20)->setVisibility(4)->setStatus(Status::STATUS_ENABLED)
            ->setStockData(['qty' => 5, 'is_in_stock' => 1]);
        return $product;
    }

    private function updateScheduledViews(bool $productScheduled): void
    {
        // On-save updates must be visible before a scheduled price indexer runs.
        if ($productScheduled) {
            $this->objects->get(ProcessorInterface::class)->update('indexer');
        }
    }

    private function enableOptions(string ...$options): void
    {
        foreach ($options as $option) {
            $path = 'run_as_root_typesense/indexing/' . $option;
            $this->objects->get(WriterInterface::class)->save($path, '1');
            $this->overrides[] = $path;
        }
        $this->objects->get(Config::class)->clean();
    }

    private function consumeOne(string $consumer): void
    {
        $config = $this->objects->get(ConsumerConfig::class)->getConsumer($consumer);
        $messages = $this->objects->get(QueueRepository::class)->get($config->getConnection(), $config->getQueue());
        self::assertCount(1, $messages, $consumer);
        $this->objects->get(ConsumerFactory::class)->get($consumer)->process(1);
        self::assertCount(0, $messages, $consumer);
    }

    private function document(string $id): ?array
    {
        try {
            return $this->client->collections[self::ALIAS]->documents[$id]->retrieve();
        } catch (ObjectNotFound) {
            return null;
        }
    }

    private function aliasTarget(): string
    {
        return $this->client->aliases[self::ALIAS]->retrieve()['collection_name'];
    }
}
