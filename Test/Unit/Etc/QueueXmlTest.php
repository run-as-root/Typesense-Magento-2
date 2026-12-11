<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

final class QueueXmlTest extends TestCase
{
    public function test_publisher_uses_the_default_connection(): void
    {
        $xml = $this->load('queue_publisher.xml');

        self::assertCount(1, $xml->xpath('//publisher[@topic="typesense.reindex"]'));
        self::assertCount(0, $xml->xpath('//publisher[@topic="typesense.reindex"]/connection'));
    }

    public function test_consumer_uses_the_default_connection(): void
    {
        $xml = $this->load('queue_consumer.xml');

        $consumers = $xml->xpath('//consumer[@name="typesenseReindexConsumer"][@queue="typesense.reindex"]');
        self::assertCount(1, $consumers);
        self::assertNull($consumers[0]['connection']);
    }

    public function test_topic_is_bound_on_the_default_exchange_and_connection(): void
    {
        $xml = $this->load('queue_topology.xml');

        $exchanges = $xml->xpath('//exchange[binding[@topic="typesense.reindex"][@destination="typesense.reindex"]]');
        self::assertCount(1, $exchanges);
        self::assertSame('magento', (string) $exchanges[0]['name']);
        self::assertNull($exchanges[0]['connection']);
    }

    private function load(string $file): \SimpleXMLElement
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/' . $file);
        self::assertNotFalse($xml);

        return $xml;
    }
}
