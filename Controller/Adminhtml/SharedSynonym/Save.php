<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Controller\Adminhtml\SharedSynonym;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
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
use RunAsRoot\TypeSense\Model\Synonym\WordList;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'RunAsRoot_TypeSense::synonyms';
    public const FORM_DATA = 'typesense_shared_synonym';

    private const FIELDS = ['type', 'root', 'synonyms', 'entity_types', 'scopes'];

    public function __construct(
        Context $context,
        private readonly SharedSynonymRepositoryInterface $repository,
        private readonly SynonymFactory $synonymFactory,
        private readonly SynonymTargetResolver $targetResolver,
        private readonly SharedSynonymPublisher $publisher,
        private readonly StoreManagerInterface $storeManager,
        private readonly WordList $wordList,
        private readonly DataPersistorInterface $dataPersistor,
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

        try {
            $this->fill($synonym);
            $this->repository->save($synonym);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            $this->dataPersistor->set(
                self::FORM_DATA,
                array_intersect_key((array) $this->getRequest()->getParams(), array_flip(self::FIELDS)),
            );

            return $toForm;
        }

        // Every collection, not only the former scope: an earlier save may have failed to remove the synonym.
        $failures = $this->publisher->publish($synonym, $id ? $this->targetResolver->getAll() : []);
        $failuresInScope = $this->targetResolver->filterInScope($synonym, $failures);
        if ($failuresInScope === []) {
            $this->messageManager->addSuccessMessage(__('The synonym has been saved.'));
        } else {
            $this->messageManager->addWarningMessage(__(
                'The synonym was saved, but these collections could not be updated: %1.'
                . ' Save it again once Typesense responds. (%2)',
                implode(', ', array_keys($failuresInScope)),
                implode('; ', array_unique($failuresInScope)),
            ));
        }

        $failuresOutOfScope = array_diff_key($failures, $failuresInScope);
        if ($failuresOutOfScope !== []) {
            $this->messageManager->addWarningMessage(__(
                'These collections are not in the scope and could not be checked for the synonym: %1.'
                . ' If it applied there before, save it again once Typesense responds. (%2)',
                implode(', ', array_keys($failuresOutOfScope)),
                implode('; ', array_unique($failuresOutOfScope)),
            ));
        }

        $overriding = $this->publisher->getOverridingAliases($synonym);
        if ($overriding !== []) {
            $this->messageManager->addWarningMessage(__(
                'These collections have their own synonym with the ID %1, which applies there until you delete it: %2.',
                $synonym->getTypesenseId(),
                implode(', ', $overriding),
            ));
        }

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
        $words = $this->wordList->parse((string) $this->getRequest()->getParam('synonyms', ''));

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
