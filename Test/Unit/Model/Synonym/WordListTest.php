<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Synonym;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Synonym\WordList;

final class WordListTest extends TestCase
{
    public function test_parses_comma_separated_words(): void
    {
        self::assertSame(
            ['phone', 'cell phone', '12" screen', '1,5 l'],
            (new WordList())->parse(" phone, cell phone ,,phone,\n12\" screen, \"1,5 l\""),
        );
        self::assertSame([], (new WordList())->parse(' , '));
    }

    public function test_words_survive_the_way_to_the_form_and_back(): void
    {
        $words = ['magnum', '1,5 l', '12" screen', '"quoted", with comma', '"quoted"', 'back\\slash'];
        $sut = new WordList();

        self::assertSame($words, $sut->parse($sut->format($words)));
    }
}
