<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

final class QueueXmlTest extends TestCase
{
    private const CONSUMERS = [
        'typesense.reindex' => 'typesenseReindexConsumer',
        'typesense.reindex.product.full' => 'typesenseProductFullReindexConsumer',
        'typesense.reindex.product.partial' => 'typesenseProductPartialReindexConsumer',
        'typesense.reindex.follow_up' => 'typesenseFollowUpReindexConsumer',
    ];

    public function test_every_topic_is_declared(): void
    {
        $xml = $this->load('communication.xml');

        foreach (array_keys(self::CONSUMERS) as $topic) {
            self::assertCount(1, $xml->xpath("//topic[@name=\"{$topic}\"][@request=\"string\"]"), $topic);
        }
    }

    public function test_publishers_use_the_default_connection(): void
    {
        $xml = $this->load('queue_publisher.xml');

        foreach (array_keys(self::CONSUMERS) as $topic) {
            self::assertCount(1, $xml->xpath("//publisher[@topic=\"{$topic}\"]"), $topic);
            self::assertCount(0, $xml->xpath("//publisher[@topic=\"{$topic}\"]/connection"), $topic);
        }
    }

    public function test_every_queue_has_its_own_consumer_on_the_default_connection(): void
    {
        $xml = $this->load('queue_consumer.xml');

        foreach (self::CONSUMERS as $queue => $consumer) {
            $consumers = $xml->xpath("//consumer[@name=\"{$consumer}\"][@queue=\"{$queue}\"]");
            self::assertCount(1, $consumers, $consumer);
            self::assertNull($consumers[0]['connection']);
            self::assertSame(
                'RunAsRoot\\TypeSense\\Queue\\Consumer\\ReindexConsumer::process',
                (string) $consumers[0]['handler'],
            );
        }
    }

    public function test_every_topic_is_bound_to_its_queue_on_the_default_exchange_and_connection(): void
    {
        $xml = $this->load('queue_topology.xml');
        self::assertCount(count(self::CONSUMERS), $xml->xpath('//binding'));

        foreach (array_keys(self::CONSUMERS) as $topic) {
            $exchanges = $xml->xpath("//exchange[binding[@topic=\"{$topic}\"][@destination=\"{$topic}\"]]");
            self::assertCount(1, $exchanges, $topic);
            self::assertSame('magento', (string) $exchanges[0]['name']);
            self::assertNull($exchanges[0]['connection']);
        }
    }

    private function load(string $file): \SimpleXMLElement
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/' . $file);
        self::assertNotFalse($xml);

        return $xml;
    }
}
