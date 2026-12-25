<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Controller\Adminhtml\SharedSynonym;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Controller\Adminhtml\SharedSynonym\Save;
use RunAsRoot\TypeSense\Model\Synonym\SharedSynonymPublisher;
use RunAsRoot\TypeSense\Model\Synonym\Synonym;
use RunAsRoot\TypeSense\Model\Synonym\SynonymFactory;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTarget;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;
use RunAsRoot\TypeSense\Model\Synonym\WordList;

final class SaveTest extends TestCase
{
    private const VALID = [
        'type' => 'one-way',
        'root' => ' strudel ',
        'synonyms' => 'apfelstrudel, marillenstrudel , apfelstrudel,',
        'entity_types' => ['product', 'unknown'],
        'scopes' => ['websites:1', 'stores:3', 'stores:99', 'nonsense'],
    ];

    /** @var list<SharedSynonymInterface> */
    private array $saved = [];

    /** @var list<list<SynonymTarget>> per publish call */
    private array $formerTargets = [];

    /** @var array<string, string> */
    private array $failures = [];

    /** @var array<string, string> */
    private array $failuresInScope = [];

    /** @var list<string> */
    private array $overriding = [];

    /** @var array<string, mixed>|null */
    private ?array $persisted = null;

    public function test_saves_and_publishes_the_posted_synonym(): void
    {
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addSuccessMessage');

        $this->save(self::VALID, $messages);

        self::assertCount(1, $this->saved);
        self::assertMatchesRegularExpression('/^syn_[0-9a-f]{12}$/', $this->saved[0]->getTypesenseId());
        self::assertSame('one-way', $this->saved[0]->getType());
        self::assertSame('strudel', $this->saved[0]->getRoot());
        self::assertSame(['apfelstrudel', 'marillenstrudel'], $this->saved[0]->getSynonyms());
        self::assertSame(['product'], $this->saved[0]->getEntityTypes());
        self::assertSame(['websites' => [1], 'stores' => [3]], $this->saved[0]->getScopes());
        self::assertSame([[]], $this->formerTargets);
        self::assertNull($this->persisted);
    }

    public function test_an_edit_keeps_the_id_and_checks_every_collection_for_the_former_scope(): void
    {
        $this->save(['id' => 7] + self::VALID, $this->createStub(ManagerInterface::class));

        self::assertSame('syn_existing', $this->saved[0]->getTypesenseId());
        self::assertSame('product_any', $this->formerTargets[0][0]->alias);
    }

    /**
     * @param array<string, mixed> $change
     * @dataProvider invalidInput
     */
    #[DataProvider('invalidInput')]
    public function test_incomplete_input_is_not_saved(array $change): void
    {
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage');

        $this->save($change + ['form_key' => 'secret'] + self::VALID, $messages);

        self::assertSame([], $this->saved);
        self::assertSame([], $this->formerTargets);
        self::assertEquals($change + self::VALID, $this->persisted);
    }

    public static function invalidInput(): iterable
    {
        yield 'no words' => [['synonyms' => ' , ']];
        yield 'one-way without a root' => [['root' => ' ']];
        yield 'multi-way with a single word' => [['type' => 'multi', 'synonyms' => 'strudel']];
        yield 'no entity type' => [['entity_types' => ['unknown']]];
        yield 'no scope' => [['scopes' => ['stores:99']]];
    }

    public function test_collections_that_were_not_updated_are_reported(): void
    {
        $this->failures = $this->failuresInScope = ['product_de' => 'timed out'];
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::never())->method('addSuccessMessage');
        $messages->expects(self::once())->method('addWarningMessage');

        $this->save(self::VALID, $messages);

        self::assertCount(1, $this->saved);
    }

    public function test_a_failure_outside_the_scope_is_only_a_warning(): void
    {
        $this->failures = ['product_loewen' => 'timed out'];
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addSuccessMessage');
        $messages->expects(self::once())->method('addWarningMessage');

        $this->save(self::VALID, $messages);
    }

    public function test_collections_that_keep_their_own_synonym_are_named(): void
    {
        $this->overriding = ['product_de'];
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addSuccessMessage');
        $messages->expects(self::once())->method('addWarningMessage');

        $this->save(self::VALID, $messages);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function save(array $params, ManagerInterface $messages): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParams')->willReturn($params);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default,
        );
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        $context->method('getMessageManager')->willReturn($messages);

        $repository = $this->createStub(SharedSynonymRepositoryInterface::class);
        $repository->method('getById')->willReturn($this->synonym()->setTypesenseId('syn_existing'));
        $repository->method('save')->willReturnCallback(
            fn (SharedSynonymInterface $synonym): SharedSynonymInterface => $this->saved[] = $synonym,
        );
        $factory = $this->createStub(SynonymFactory::class);
        $factory->method('create')->willReturn($this->synonym());
        $resolver = $this->createStub(SynonymTargetResolver::class);
        $resolver->method('getEntityTypes')->willReturn(['product', 'category']);
        $resolver->method('getAll')->willReturn([new SynonymTarget('product', 1, 1, 'product_any')]);
        $resolver->method('filterInScope')->willReturn($this->failuresInScope);
        $publisher = $this->createStub(SharedSynonymPublisher::class);
        $publisher->method('publish')->willReturnCallback(
            function (SharedSynonymInterface $synonym, array $formerTargets): array {
                $this->formerTargets[] = $formerTargets;

                return $this->failures;
            },
        );
        $publisher->method('getOverridingAliases')->willReturn($this->overriding);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn([1 => $this->createStub(Website::class)]);
        $storeManager->method('getStores')->willReturn([3 => $this->createStub(Store::class)]);

        $dataPersistor = $this->createStub(DataPersistorInterface::class);
        $dataPersistor->method('set')->willReturnCallback(function (string $key, mixed $data): void {
            $this->persisted = $data;
        });

        (new Save(
            $context,
            $repository,
            $factory,
            $resolver,
            $publisher,
            $storeManager,
            new WordList(),
            $dataPersistor,
        ))->execute();
    }

    private function synonym(): Synonym
    {
        return (new ReflectionClass(Synonym::class))->newInstanceWithoutConstructor();
    }
}
