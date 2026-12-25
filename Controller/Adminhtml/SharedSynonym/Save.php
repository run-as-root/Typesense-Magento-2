<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Controller\Adminhtml\SharedSynonym;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'RunAsRoot_TypeSense::synonyms';

    public function __construct(
        Context $context,
        private readonly SharedSynonymRepositoryInterface $repository,
        private readonly SynonymFactory $synonymFactory,
        private readonly SynonymTargetResolver $targetResolver,
        private readonly SharedSynonymPublisher $publisher,
        private readonly StoreManagerInterface $storeManager,
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $id = (int) $this->getRequest()->getParam('id');
        $toList = $this->resultRedirectFactory->create()->setPath('*/synonym/index');
        $toForm = $this->resultRedirectFactory->create()->setPath('*/synonym/index', $id ? ['id' => $id] : []);

        try {
            $synonym = $id ? $this->repository->getById($id) : $this->createSynonym();
        } catch (NoSuchEntityException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());

            return $toList;
        }

        // Read before the change: the synonym has to leave the collections that are out of scope afterwards.
        $previousTargets = $id ? $this->targetResolver->resolve($synonym) : [];

        try {
            $this->fill($synonym);
            $this->repository->save($synonym);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());

            return $toForm;
        }

        $failures = $this->publisher->publish($synonym, $previousTargets);
        if ($failures === []) {
            $this->messageManager->addSuccessMessage(__('The synonym has been saved.'));

            return $toList;
        }

        $this->messageManager->addWarningMessage(__(
            'The synonym was saved, but these collections could not be updated: %1.'
            . ' Save it again, or run a full reindex. (%2)',
            implode(', ', array_keys($failures)),
            implode('; ', array_unique($failures)),
        ));

        return $toList;
    }

    private function createSynonym(): SharedSynonymInterface
    {
        return $this->synonymFactory->create()->setTypesenseId('syn_' . bin2hex(random_bytes(6)));
    }

    /**
     * @throws LocalizedException
     */
    private function fill(SharedSynonymInterface $synonym): void
    {
        $isOneWay = $this->getRequest()->getParam('type') === SynonymInterface::TYPE_ONE_WAY;
        $root = trim((string) $this->getRequest()->getParam('root', ''));
        $words = $this->getWords();

        if ($isOneWay && $root === '') {
            throw new LocalizedException(__('Root word is required for one-way synonyms.'));
        }
        if ($words === []) {
            throw new LocalizedException(__('At least one synonym word is required.'));
        }
        if (!$isOneWay && count($words) < 2) {
            throw new LocalizedException(__('A multi-way synonym needs at least two words.'));
        }

        $entityTypes = array_values(array_intersect(
            $this->targetResolver->getEntityTypes(),
            (array) $this->getRequest()->getParam('entity_types', []),
        ));
        if ($entityTypes === []) {
            throw new LocalizedException(__('Select at least one content type.'));
        }

        $scopes = $this->getScopes();
        if ($scopes === []) {
            throw new LocalizedException(__('Select where the synonym applies.'));
        }

        $synonym->setType($isOneWay ? SynonymInterface::TYPE_ONE_WAY : SynonymInterface::TYPE_MULTI);
        $synonym->setRoot($isOneWay ? $root : null);
        $synonym->setSynonyms($words);
        $synonym->setEntityTypes($entityTypes);
        $synonym->setScopes($scopes);
    }

    /**
     * @return list<string>
     */
    private function getWords(): array
    {
        $words = array_map('trim', explode(',', (string) $this->getRequest()->getParam('synonyms', '')));

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => $word !== '')));
    }

    /**
     * Posted as "<scope>:<ID>". IDs of websites and store views that do not exist are dropped.
     *
     * @return array<string, int[]>
     */
    private function getScopes(): array
    {
        $existing = [
            SharedSynonymInterface::SCOPE_DEFAULT => [0],
            SharedSynonymInterface::SCOPE_WEBSITES => array_keys($this->storeManager->getWebsites()),
            SharedSynonymInterface::SCOPE_STORES => array_keys($this->storeManager->getStores()),
        ];

        $scopes = [];
        $posted = (array) $this->getRequest()->getParam('scopes', []);
        foreach ($posted as $value) {
            [$scope, $scopeId] = array_pad(explode(':', (string) $value, 2), 2, '');
            if (in_array((int) $scopeId, $existing[$scope] ?? [], true)) {
                $scopes[$scope][] = (int) $scopeId;
            }
        }

        return $scopes;
    }
}
