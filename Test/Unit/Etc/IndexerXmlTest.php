<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

final class IndexerXmlTest extends TestCase
{
    public function test_product_indexer_depends_on_the_price_index(): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/indexer.xml');
        self::assertNotFalse($xml);

        $dependencies = $xml->xpath('//indexer[@id="typesense_product"]/dependencies/indexer/@id');

        self::assertNotFalse($dependencies);
        self::assertContains('catalog_product_price', array_map('strval', $dependencies));
    }

    public function test_product_indexer_depends_on_the_stock_index(): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/indexer.xml');
        self::assertNotFalse($xml);

        $dependencies = $xml->xpath('//indexer[@id="typesense_product"]/dependencies/indexer/@id');

        self::assertNotFalse($dependencies);
        self::assertContains('cataloginventory_stock', array_map('strval', $dependencies));
    }
}
