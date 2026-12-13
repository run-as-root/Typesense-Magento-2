<?php

declare(strict_types=1);

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;

if (PHP_SAPI !== 'cli' || getcwd() !== '/tmp/store') {
    throw new RuntimeException('Run the disposable Mage-OS job through Test/ci/mage-os.sh.');
}
require getcwd() . '/app/bootstrap.php';
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objects->get(State::class)->setAreaCode('adminhtml');

if (($argv[1] ?? '') === 'verify') {
    $client = $objects->get(TypeSenseClientFactoryInterface::class)->create(1);
    $rule = $client->analyticsV1->rules()['rar_suggestion_default_popular']->retrieve();
    if (($rule['type'] ?? null) !== 'popular_queries'
        || ($rule['params']['source']['collections'] ?? null) !== ['rar_product_default']
        || ($rule['params']['destination']['collection'] ?? null) !== 'rar_suggestion_default'
        || $client->collections['rar_product_default']->retrieve()['num_documents'] < 3
    ) {
        throw new RuntimeException('The product index or suggestion analytics rule is missing.');
    }
    echo "Verified Typesense 29 suggestion analytics.\n";
    $session = $objects->get(Session::class);
    $session->setCustomerGroupId(2);
    $product = $objects->get(ProductRepositoryInterface::class)->get('TEST-Sage', false, 1);
    $id = (int) $product->getId();
    if ((float) $product->getPriceInfo()->getPrice('final_price')->getValue() !== 12.0) {
        throw new RuntimeException('Expected the wholesale fixture to have its own price.');
    }
    $objects->get(IndexerOrchestratorInterface::class)->reindex('product', [$id]);
    $doc = $client->collections['rar_product_default']->documents[(string) $id]->retrieve();
    if ((float) $doc['final_price'] !== 20.0 || (int) $session->getCustomerGroupId() !== 2) {
        throw new RuntimeException('The public index must use guest prices and preserve the session.');
    }
    echo "Verified public pricing during a wholesale reindex.\n";
    return;
}

if (($argv[1] ?? '') !== 'seed' || !getenv('TYPESENSE_API_KEY')) {
    throw new RuntimeException('Missing seed configuration.');
}
$products = $objects->get(ProductRepositoryInterface::class);
foreach (['Sage', 'Blue', 'Red'] as $color) {
    $product = $objects->create(Product::class);
    $product->setAttributeSetId($product->getDefaultAttributeSetId())
        ->setTypeId('simple')->setSku('TEST-' . $color)->setName($color . ' Bag')
        ->setWebsiteIds([1])->setPrice(20)->setVisibility(4)->setStatus(1)
        ->setStockData(['qty' => 5, 'is_in_stock' => 1]);
    if ($color === 'Sage') {
        $product->setTierPrice([['website_id' => 0, 'cust_group' => 2, 'price_qty' => 1, 'price' => 12]]);
    }
    $products->save($product);
}

$writer = $objects->get(WriterInterface::class);
foreach ([
    'enabled' => '1',
    'host' => 'typesense',
    'protocol' => 'http',
    'api_key' => $objects->get(EncryptorInterface::class)->encrypt(getenv('TYPESENSE_API_KEY')),
] as $path => $value) {
    $writer->save('run_as_root_typesense/general/' . $path, $value);
}
