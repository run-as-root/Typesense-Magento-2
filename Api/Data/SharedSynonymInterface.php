<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Api\Data;

/**
 * A synonym that is kept once and applied to every collection in its scope, instead of belonging to one collection.
 */
interface SharedSynonymInterface extends SynonymInterface
{
    public const SCOPE_DEFAULT = 'default';
    public const SCOPE_WEBSITES = 'websites';
    public const SCOPE_STORES = 'stores';

    /**
     * @return string[] entity types of the indexers whose collections get the synonym, e.g. product
     */
    public function getEntityTypes(): array;

    /**
     * @param string[] $entityTypes
     */
    public function setEntityTypes(array $entityTypes): self;

    /**
     * @return array<string, int[]> website IDs under "websites", store view IDs under "stores", [0] under "default"
     */
    public function getScopes(): array;

    /**
     * The default scope covers every store view, so it replaces all others.
     *
     * @param array<string, int[]> $scopes
     */
    public function setScopes(array $scopes): self;
}
