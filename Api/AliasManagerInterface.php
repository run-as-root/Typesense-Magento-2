<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Api;

interface AliasManagerInterface
{
    public function upsertAlias(string $aliasName, string $collectionName, ?int $storeId = null): array;
    public function getAlias(string $aliasName, ?int $storeId = null): array;
    public function deleteAlias(string $aliasName, ?int $storeId = null): array;
    public function listAliases(?int $storeId = null): array;
    public function aliasExists(string $aliasName, ?int $storeId = null): bool;
}
