<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

/**
 * The words of a synonym as one line of comma-separated text. A word that contains a comma is quoted.
 */
class WordList
{
    /**
     * @return list<string> unique, trimmed and without empty words
     */
    public function parse(string $text): array
    {
        // Line breaks have no meaning here, but would end the record.
        $words = str_getcsv(str_replace(["\r", "\n"], ' ', $text), ',', '"', '');
        $words = array_map(static fn (?string $word): string => trim((string) $word), $words);

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => $word !== '')));
    }

    /**
     * @param string[] $words
     */
    public function format(array $words): string
    {
        return implode(', ', array_map(
            static fn (string $word): string => str_contains($word, ',') || str_starts_with($word, '"')
                ? '"' . str_replace('"', '""', $word) . '"'
                : $word,
            $words,
        ));
    }
}
