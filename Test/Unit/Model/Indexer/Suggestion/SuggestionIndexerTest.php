<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Suggestion;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;
use RunAsRoot\TypeSense\Model\Indexer\Suggestion\SuggestionIndexer;

final class SuggestionIndexerTest extends TestCase
{
    public function test_full_reindex_provisions_the_suggestion_entity(): void
    {
        $dispatcher = $this->createMock(ReindexDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with('suggestion');

        (new SuggestionIndexer($dispatcher))->executeFull();
    }

    public function test_row_updates_do_nothing_because_typesense_maintains_the_documents(): void
    {
        $dispatcher = $this->createMock(ReindexDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $sut = new SuggestionIndexer($dispatcher);

        $sut->executeList([4, 5]);
        $sut->executeList([]);
        $sut->executeRow(4);
    }
}
