<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SynonymRepositoryInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;

class CollectionSynonymImporter
{
    public function __construct(
        private readonly TypeSenseClientFactoryInterface $clientFactory,
        private readonly SynonymRepositoryInterface $repository,
        private readonly SynonymFactory $synonymFactory,
        private readonly SynonymPusher $pusher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{created: int, updated: int, unchanged: int, failed: int}
     * @throws \Typesense\Exceptions\ObjectNotFound When the source collection does not exist
     */
    public function import(string $sourceCollection, string $targetAlias, bool $dryRun): array
    {
        $client = $this->clientFactory->create();
        $retrieved = $client->collections[$sourceCollection]->synonyms->retrieve();

        $result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];
        foreach ($retrieved['synonyms'] ?? [] as $remote) {
            $outcome = $this->upsert($remote, $targetAlias, $dryRun);
            ++$result[$outcome];
        }

        return $result;
    }

    /**
     * @param array{id: string, root?: string, synonyms?: list<string>} $remote
     * @return 'created'|'updated'|'unchanged'|'failed'
     */
    private function upsert(array $remote, string $targetAlias, bool $dryRun): string
    {
        $typesenseId = (string) $remote['id'];
        $root = trim((string) ($remote['root'] ?? ''));
        $type = $root === '' ? SynonymInterface::TYPE_MULTI : SynonymInterface::TYPE_ONE_WAY;
        $root = $root === '' ? null : $root;
        $words = [];
        foreach ($remote['synonyms'] ?? [] as $word) {
            $word = trim((string) $word);
            if ($word !== '') {
                $words[] = $word;
            }
        }

        try {
            $synonym = $this->repository->getByTypesenseId($targetAlias, $typesenseId);
            $isNew = false;
        } catch (NoSuchEntityException) {
            $synonym = $this->synonymFactory->create()
                ->setCollectionName($targetAlias)
                ->setTypesenseId($typesenseId);
            $isNew = true;
        }

        $isUnchanged = !$isNew
            && $synonym->getType() === $type
            && $synonym->getRoot() === $root
            && $synonym->getSynonyms() === $words;
        if ($isUnchanged) {
            return 'unchanged';
        }

        $outcome = $isNew ? 'created' : 'updated';
        if ($dryRun) {
            return $outcome;
        }

        try {
            $synonym->setType($type)->setRoot($root)->setSynonyms($words);
            // Saved only after a successful push, so a failed push is found changed and retried on the next run.
            $this->pusher->push($synonym, $targetAlias);
            $this->repository->save($synonym);
        } catch (\Throwable $e) {
            $this->logger->error('Synonym import failed', [
                'collection' => $targetAlias,
                'typesense_id' => $typesenseId,
                'error' => $e->getMessage(),
            ]);

            return 'failed';
        }

        return $outcome;
    }
}
