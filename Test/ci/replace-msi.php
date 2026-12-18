<?php

declare(strict_types=1);

// Reads installed package names from stdin and replaces every MSI package in ./composer.json.
$composer = json_decode((string) file_get_contents('composer.json'), true, flags: JSON_THROW_ON_ERROR);
$replaced = 0;
foreach (explode("\n", (string) stream_get_contents(STDIN)) as $package) {
    $package = trim($package);
    if (preg_match('#^(magento|mage-os)/(module-inventory|inventory-)#', $package) === 1) {
        $composer['replace'][$package] = '*';
        $replaced++;
    }
}
if ($replaced === 0) {
    throw new RuntimeException('No MSI packages found to replace.');
}
file_put_contents('composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "Replaced $replaced MSI packages.\n";
