<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\CmsPage;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;
use RunAsRoot\TypeSense\Model\Indexer\CmsPage\CmsPageIndexer;

final class CmsPageIndexerTest extends TestCase
{
    public function test_empty_id_list_does_not_trigger_a_full_reindex(): void
    {
        $dispatcher = $this->createMock(ReindexDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $sut = new CmsPageIndexer($dispatcher);

        $sut->executeList([]);
        $sut->execute([]);
    }

    public function test_id_list_is_reindexed_partially(): void
    {
        $dispatcher = $this->createMock(ReindexDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with('cms_page', [4, 5]);

        (new CmsPageIndexer($dispatcher))->executeList(['4', '5']);
    }
}
