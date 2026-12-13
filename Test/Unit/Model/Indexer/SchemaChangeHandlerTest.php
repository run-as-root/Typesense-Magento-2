<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer;

use Magento\Framework\App\Cache\TypeListInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Indexer\SchemaChangeHandler;
use RunAsRoot\TypeSense\Model\Listing\CollectionFieldProvider;

final class SchemaChangeHandlerTest extends TestCase
{
    private function createSubject(
        TypeListInterface $cacheTypeList,
        ?CollectionFieldProvider $fieldProvider = null,
        ?LoggerInterface $logger = null,
    ): SchemaChangeHandler {
        return new SchemaChangeHandler(
            $fieldProvider ?? $this->createStub(CollectionFieldProvider::class),
            $cacheTypeList,
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    public function test_forgets_the_fields_of_every_changed_collection_and_cleans_the_full_page_cache_once(): void
    {
        $invalidated = [];
        $fieldProvider = $this->createStub(CollectionFieldProvider::class);
        $fieldProvider->method('invalidate')->willReturnCallback(
            static function (string $collection) use (&$invalidated): void {
                $invalidated[] = $collection;
            },
        );
        $cacheTypeList = $this->createMock(TypeListInterface::class);
        $cacheTypeList->expects(self::once())->method('cleanType')->with('full_page');

        $sut = $this->createSubject($cacheTypeList, $fieldProvider);
        $sut->handle(['rar_product_de', 'rar_product_at']);

        self::assertSame(['rar_product_de', 'rar_product_at'], $invalidated);
    }

    public function test_does_nothing_without_changed_collections(): void
    {
        $fieldProvider = $this->createMock(CollectionFieldProvider::class);
        $fieldProvider->expects(self::never())->method('invalidate');
        $cacheTypeList = $this->createMock(TypeListInterface::class);
        $cacheTypeList->expects(self::never())->method('cleanType');

        $this->createSubject($cacheTypeList, $fieldProvider)->handle([]);
    }

    public function test_a_failing_cache_clean_is_logged_not_thrown(): void
    {
        $cacheTypeList = $this->createStub(TypeListInterface::class);
        $cacheTypeList->method('cleanType')->willThrowException(new \RuntimeException('redis down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('redis down'));

        $this->createSubject(cacheTypeList: $cacheTypeList, logger: $logger)->handle(['rar_product_de']);
    }
}
