<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Api;

interface CollectionManagerInterface
{
    public function createCollection(string $name, array $schema, ?int $storeId = null): array;
    public function deleteCollection(string $name, ?int $storeId = null): array;
    public function getCollection(string $name, ?int $storeId = null): array;
    public function listCollections(?int $storeId = null): array;
    public function collectionExists(string $name, ?int $storeId = null): bool;
}
