<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Api;

use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;

/**
 * Stores shared synonyms. Writing them to Typesense is up to the caller, or to the next full rebuild.
 */
interface SharedSynonymRepositoryInterface
{
    /**
     * @throws CouldNotSaveException
     */
    public function save(SharedSynonymInterface $synonym): SharedSynonymInterface;

    /**
     * @throws CouldNotDeleteException
     */
    public function delete(SharedSynonymInterface $synonym): void;

    /**
     * @throws NoSuchEntityException
     */
    public function getById(int $id): SharedSynonymInterface;

    /**
     * @throws NoSuchEntityException
     */
    public function getByTypesenseId(string $typesenseId): SharedSynonymInterface;

    /**
     * @return SharedSynonymInterface[]
     */
    public function getList(): array;

    /**
     * @return SharedSynonymInterface[] the synonyms whose scope covers the store view, through its website too
     */
    public function getByStore(int $storeId): array;
}
