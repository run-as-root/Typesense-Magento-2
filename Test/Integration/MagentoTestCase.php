<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\MutableScopeConfig;
use Magento\Framework\App\State;
use Magento\Framework\FlagManager;
use Magento\Framework\ObjectManager\Config\Compiled;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Model\Collection\Applier\RankingCheckApplier;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfig;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use Typesense\Client;
use Typesense\Exceptions\ObjectNotFound;

/** Opt in on a disposable Magento installation with a populated default store and a dedicated Typesense server. */
abstract class MagentoTestCase extends TestCase
{
    // Magento 2.4.7 reads and nulls every test property during cleanup, even after a skip.
    protected ?ObjectManagerInterface $objects = null;
    protected ?Client $client = null;
    protected ?IndexerOrchestratorInterface $indexer = null;
    protected ?MutableScopeConfig $config = null;
    protected ?string $alias = null;
    protected ?int $storeId = null;
    protected ?string $storeCode = null;

    protected function setUp(): void
    {
        $root = getenv('TYPESENSE_TEST_MAGENTO_ROOT');
        if (!$root) {
            self::markTestSkipped('Set TYPESENSE_TEST_MAGENTO_ROOT to an isolated Magento test installation.');
        }
        require_once $root . '/app/bootstrap.php';
        $this->objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $di = $this->objects->get(ConfigInterface::class);
        foreach ([TypeSenseConfig::class => 'scopeConfig', RankingCheckApplier::class => 'scope'] as $class => $arg) {
            if ($di instanceof Compiled) {
                // Compiled DI replaces the entire constructor argument list.
                $arguments = $di->getArguments($class);
                $arguments[$arg] = ['_i_' => MutableScopeConfig::class];
                $di->extend(['arguments' => [$class => $arguments]]);
            } else {
                $di->extend([$class => ['arguments' => [$arg => ['instance' => MutableScopeConfig::class]]]]);
            }
        }
        $this->objects->get(State::class)->setAreaCode('frontend');
        $this->config = $this->objects->get(MutableScopeConfig::class);
        $stores = $this->objects->get(IndexableStoreResolver::class)->getStores('product');
        self::assertCount(1, $stores, 'The fixture needs exactly one enabled product store.');
        $this->storeId = (int) $stores[0]->getId();
        $this->storeCode = (string) $stores[0]->getCode();

        $prefix = 'integration_' . bin2hex(random_bytes(6));
        $this->configure('general/index_prefix', $prefix);
        $this->configure('indexing/zero_downtime_enabled', 1);
        $this->configure('indexing/batch_size', 2);
        $this->configure('search/ranking_checks', '');
        $name = $this->objects->get(CollectionNameResolverInterface::class)
            ->resolve('product', $this->storeCode, $this->storeId);
        self::assertSame($prefix . '_product_' . $this->storeCode, $name);
        $this->alias = $name;
        $this->client = $this->objects->get(TypeSenseClientFactoryInterface::class)->create($this->storeId);
        $this->indexer = $this->objects->get(IndexerOrchestratorInterface::class);
    }

    protected function configure(string $path, string|int $value): void
    {
        $this->config->setValue('run_as_root_typesense/' . $path, $value, 'store', $this->storeId);
    }

    protected function tearDown(): void
    {
        if (!isset($this->client, $this->alias)) {
            return;
        }

        try {
            $this->client->aliases[$this->alias]->delete();
        } catch (ObjectNotFound) {
            // In-place builds create no alias.
        }
        foreach ($this->client->collections->retrieve() as $collection) {
            $name = $collection['name'];
            if ($name === $this->alias || str_starts_with($name, $this->alias . '_v')) {
                $this->client->collections[$name]->delete();
            }
        }
        $flags = $this->objects->get(FlagManager::class);
        $flags->deleteFlag('typesense_swap_' . hash('sha256', $this->alias));
        $flags->deleteFlag('typesense_product_import_' . hash('sha256', $this->alias));
    }
}
