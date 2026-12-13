<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Controller\Adminhtml\BoostRule;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\Filter\Date as DateFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\BoostRuleRepositoryInterface;
use RunAsRoot\TypeSense\Controller\Adminhtml\BoostRule\Save;
use RunAsRoot\TypeSense\Model\Boost\BoostRule;
use RunAsRoot\TypeSense\Model\Boost\BoostRuleFactory;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\VirtualRule\AllowedAttributeValidator;
use RunAsRoot\TypeSense\Model\VirtualRule\Condition\Combine;
use RunAsRoot\TypeSense\Model\VirtualRule\Condition\ConditionsRule;
use RunAsRoot\TypeSense\Model\VirtualRule\Condition\ConditionsRuleFactory;
use RunAsRoot\TypeSense\Model\VirtualRule\Condition\Product;

final class SaveTest extends TestCase
{
    private BoostRuleRepositoryInterface&Stub $repository;
    private BoostRuleFactory&Stub $ruleFactory;
    private ConditionsRuleFactory&Stub $conditionsRuleFactory;
    private TypeSenseConfigInterface&Stub $config;
    private Redirect&Stub $redirect;
    private TypeListInterface&Stub $cacheTypeList;
    private Save $sut;

    /** @var array<string, mixed> */
    private array $params = [];

    private function setUpFixture(
        (Redirect&Stub)|null $redirect = null,
        ?ManagerInterface $messageManager = null,
        (BoostRuleRepositoryInterface&Stub)|null $repository = null,
        (TypeSenseConfigInterface&Stub)|null $config = null,
        (TypeListInterface&Stub)|null $cacheTypeList = null,
        ?LoggerInterface $logger = null,
    ): void {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn(string $key, $default = null) => $this->params[$key] ?? $default,
        );

        $this->redirect = $redirect ?? $this->createStub(Redirect::class);
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($this->redirect);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        $context->method('getMessageManager')
            ->willReturn($messageManager ?? $this->createStub(ManagerInterface::class));

        $this->repository = $repository ?? $this->createStub(BoostRuleRepositoryInterface::class);
        $this->ruleFactory = $this->createStub(BoostRuleFactory::class);
        $this->conditionsRuleFactory = $this->createStub(ConditionsRuleFactory::class);
        $this->config = $config ?? $this->createStub(TypeSenseConfigInterface::class);
        $this->cacheTypeList = $cacheTypeList ?? $this->createStub(TypeListInterface::class);

        $dateFilter = $this->createStub(DateFilter::class);
        $dateFilter->method('filter')->willReturnCallback(
            static fn(string $value): string => \DateTime::createFromFormat('m/d/Y', $value)->format('Y-m-d'),
        );

        $this->sut = new Save(
            $context,
            $this->repository,
            $this->ruleFactory,
            $this->conditionsRuleFactory,
            new AllowedAttributeValidator($this->config),
            new \RunAsRoot\TypeSense\Model\VirtualRule\ConditionsToFilterByCompiler(
                $this->createStub(\Magento\Eav\Model\Config::class),
            ),
            $dateFilter,
            $this->cacheTypeList,
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    public function test_save_rejects_disallowed_attributes(): void
    {
        $redirect = $this->createMock(Redirect::class);
        $messageManager = $this->createMock(ManagerInterface::class);
        $repository = $this->createMock(BoostRuleRepositoryInterface::class);
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $cacheTypeList = $this->createMock(TypeListInterface::class);
        $this->setUpFixture(
            redirect: $redirect,
            messageManager: $messageManager,
            repository: $repository,
            config: $config,
            cacheTypeList: $cacheTypeList,
        );

        $this->params = $this->postedForm(['rule_id' => '4']);
        $this->stubParsedConditions($this->conditionsTree(['sku', 'not_an_allowed_attribute']));
        $config->method('getAdditionalAttributes')->with(1)->willReturn(['color']);

        $repository->expects(self::never())->method('save');
        $cacheTypeList->expects(self::never())->method('cleanType');
        $messageManager->expects(self::once())
            ->method('addErrorMessage')
            ->with(self::callback(
                static fn($message): bool => str_contains((string) $message, 'not_an_allowed_attribute')
                    && !str_contains((string) $message, 'sku'),
            ));
        $redirect->expects(self::once())->method('setPath')->with('*/*/edit', ['id' => 4])->willReturnSelf();

        $this->sut->execute();
    }

    public function test_save_persists_conditions_as_json(): void
    {
        $redirect = $this->createMock(Redirect::class);
        $messageManager = $this->createMock(ManagerInterface::class);
        $repository = $this->createMock(BoostRuleRepositoryInterface::class);
        $this->setUpFixture(redirect: $redirect, messageManager: $messageManager, repository: $repository);

        $this->params = $this->postedForm(['from_date' => '12/01/2026', 'to_date' => '']);
        $conditionsTree = $this->conditionsTree(['sku', 'color']);
        $this->stubParsedConditions($conditionsTree);
        $this->config->method('getAdditionalAttributes')->willReturn(['color']);

        $rule = $this->createMock(BoostRule::class);
        $rule->method('getId')->willReturn(11);
        $this->ruleFactory->method('create')->willReturn($rule);

        $rule->expects(self::once())->method('setName')->with('Promote house brand')->willReturnSelf();
        $rule->expects(self::once())->method('setStoreId')->with(1)->willReturnSelf();
        $rule->expects(self::once())->method('setIsActive')->with(true)->willReturnSelf();
        $rule->expects(self::once())->method('setWeight')->with(25)->willReturnSelf();
        $rule->expects(self::once())->method('setApplyToSearch')->with(true)->willReturnSelf();
        $rule->expects(self::once())->method('setApplyToCategory')->with(false)->willReturnSelf();
        $rule->expects(self::once())->method('setFromDate')->with('2026-12-01')->willReturnSelf();
        $rule->expects(self::once())->method('setToDate')->with(null)->willReturnSelf();
        $rule->expects(self::once())
            ->method('setConditionsSerialized')
            ->with(json_encode($conditionsTree, JSON_THROW_ON_ERROR))
            ->willReturnSelf();

        $repository->expects(self::once())->method('save')->with($rule)->willReturn($rule);
        $messageManager->expects(self::once())->method('addSuccessMessage');
        $messageManager->expects(self::never())->method('addErrorMessage');
        $redirect->expects(self::once())->method('setPath')->with('*/*/edit', ['id' => 11])->willReturnSelf();

        $this->sut->execute();
    }

    public function test_successful_save_cleans_full_page_cache(): void
    {
        $cacheTypeList = $this->createMock(TypeListInterface::class);
        $this->setUpFixture(cacheTypeList: $cacheTypeList);

        $this->params = $this->postedForm();
        $this->stubParsedConditions($this->conditionsTree(['sku']));
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $rule = $this->createStub(BoostRule::class);
        $rule->method('getId')->willReturn(11);
        $this->ruleFactory->method('create')->willReturn($rule);
        $this->repository->method('save')->willReturn($rule);
        $this->redirect->method('setPath')->willReturnSelf();

        $cacheTypeList->expects(self::once())->method('cleanType')->with('full_page');

        $this->sut->execute();
    }

    public function test_cache_clean_failure_after_save_shows_warning_not_error(): void
    {
        $redirect = $this->createMock(Redirect::class);
        $messageManager = $this->createMock(ManagerInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $this->setUpFixture(redirect: $redirect, messageManager: $messageManager, logger: $logger);

        $this->params = $this->postedForm();
        $this->stubParsedConditions($this->conditionsTree(['sku']));
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $rule = $this->createStub(BoostRule::class);
        $rule->method('getId')->willReturn(11);
        $this->ruleFactory->method('create')->willReturn($rule);
        $this->repository->method('save')->willReturn($rule);
        $this->cacheTypeList->method('cleanType')->willThrowException(new \RuntimeException('redis down'));

        $messageManager->expects(self::never())->method('addErrorMessage');
        $messageManager->expects(self::once())
            ->method('addWarningMessage')
            ->with(self::callback(static fn($message): bool => str_contains((string) $message, 'flush')));
        $logger->expects(self::once())->method('error');
        $redirect->expects(self::once())->method('setPath')->with('*/*/edit', ['id' => 11])->willReturnSelf();

        $this->sut->execute();
    }

    public function test_save_warns_when_a_condition_value_contains_parentheses(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $repository = $this->createMock(BoostRuleRepositoryInterface::class);
        $this->setUpFixture(messageManager: $messageManager, repository: $repository);

        $this->params = $this->postedForm();
        $conditionsTree = $this->conditionsTree(['sku']);
        $conditionsTree['conditions'][0]['value'] = 'Birne (alt';
        $this->stubParsedConditions($conditionsTree);
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $rule = $this->createStub(BoostRule::class);
        $rule->method('getId')->willReturn(11);
        $this->ruleFactory->method('create')->willReturn($rule);
        $this->redirect->method('setPath')->willReturnSelf();

        $repository->expects(self::once())->method('save')->willReturn($rule);
        $messageManager->expects(self::once())
            ->method('addWarningMessage')
            ->with(self::callback(static fn($message): bool => str_contains((string) $message, 'parenthes')));

        $this->sut->execute();
    }

    public function test_save_does_not_warn_without_parentheses_in_values(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $this->setUpFixture(messageManager: $messageManager);

        $this->params = $this->postedForm();
        $this->stubParsedConditions($this->conditionsTree(['sku']));
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $rule = $this->createStub(BoostRule::class);
        $rule->method('getId')->willReturn(11);
        $this->ruleFactory->method('create')->willReturn($rule);
        $this->repository->method('save')->willReturn($rule);
        $this->redirect->method('setPath')->willReturnSelf();

        $messageManager->expects(self::never())->method('addWarningMessage');

        $this->sut->execute();
    }

    public function test_failed_save_does_not_clean_full_page_cache(): void
    {
        $cacheTypeList = $this->createMock(TypeListInterface::class);
        $this->setUpFixture(cacheTypeList: $cacheTypeList);

        $this->params = $this->postedForm();
        $this->stubParsedConditions($this->conditionsTree(['sku']));
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $this->ruleFactory->method('create')->willReturn($this->createStub(BoostRule::class));
        $this->repository->method('save')->willThrowException(new \RuntimeException('db down'));
        $this->redirect->method('setPath')->willReturnSelf();

        $cacheTypeList->expects(self::never())->method('cleanType');

        $this->sut->execute();
    }

    public function test_save_rejects_from_date_after_to_date(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $repository = $this->createMock(BoostRuleRepositoryInterface::class);
        $this->setUpFixture(messageManager: $messageManager, repository: $repository);

        $this->params = $this->postedForm(['from_date' => '12/31/2026', 'to_date' => '12/01/2026']);
        $this->stubParsedConditions($this->conditionsTree(['sku']));
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $repository->expects(self::never())->method('save');
        $messageManager->expects(self::once())->method('addErrorMessage');
        $this->redirect->method('setPath')->willReturnSelf();

        $this->sut->execute();
    }

    public function test_save_accepts_negative_weight_to_demote(): void
    {
        $messageManager = $this->createMock(ManagerInterface::class);
        $repository = $this->createMock(BoostRuleRepositoryInterface::class);
        $this->setUpFixture(messageManager: $messageManager, repository: $repository);

        $this->params = $this->postedForm(['weight' => '-50']);
        $this->stubParsedConditions($this->conditionsTree(['sku']));
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $rule = $this->createMock(BoostRule::class);
        $rule->method('getId')->willReturn(12);
        $this->ruleFactory->method('create')->willReturn($rule);
        $rule->expects(self::once())->method('setWeight')->with(-50)->willReturnSelf();

        $repository->expects(self::once())->method('save')->with($rule)->willReturn($rule);
        $messageManager->expects(self::never())->method('addErrorMessage');
        $this->redirect->method('setPath')->willReturnSelf();

        $this->sut->execute();
    }

    /** @dataProvider invalidWeightProvider */
    #[DataProvider('invalidWeightProvider')]
    public function test_save_rejects_weight_that_is_not_a_non_zero_integer(mixed $weight): void
    {
        $redirect = $this->createMock(Redirect::class);
        $messageManager = $this->createMock(ManagerInterface::class);
        $repository = $this->createMock(BoostRuleRepositoryInterface::class);
        $this->setUpFixture(redirect: $redirect, messageManager: $messageManager, repository: $repository);

        $this->params = $this->postedForm(['rule_id' => '4', 'weight' => $weight]);
        $this->stubParsedConditions($this->conditionsTree(['sku']));
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $repository->expects(self::never())->method('save');
        $messageManager->expects(self::once())
            ->method('addErrorMessage')
            ->with(self::callback(static fn($message): bool => str_contains((string) $message, 'weight')));
        $redirect->expects(self::once())->method('setPath')->with('*/*/edit', ['id' => 4])->willReturnSelf();

        $this->sut->execute();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidWeightProvider(): array
    {
        return [
            'zero' => ['0'],
            'empty' => [''],
            'missing' => [null],
            'not a number' => ['abc'],
            'decimal' => ['1.5'],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function postedForm(array $overrides = []): array
    {
        return array_merge(
            [
                'name' => ' Promote house brand ',
                'store_id' => '1',
                'is_active' => '1',
                'weight' => '25',
                'apply_to_search' => '1',
                'apply_to_category' => '0',
                'rule' => ['conditions' => ['1' => ['type' => Combine::class, 'aggregator' => 'all', 'value' => '1']]],
            ],
            $overrides,
        );
    }

    /**
     * @param string[] $attributes
     * @return array<string, mixed>
     */
    private function conditionsTree(array $attributes): array
    {
        return [
            'type' => Combine::class,
            'aggregator' => 'all',
            'value' => '1',
            'conditions' => array_map(
                static fn(string $attribute): array => [
                    'type' => Product::class,
                    'attribute' => $attribute,
                    'operator' => '==',
                    'value' => 'some-value',
                ],
                $attributes,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $conditionsTree
     */
    private function stubParsedConditions(array $conditionsTree): void
    {
        $combine = $this->createStub(Combine::class);
        $combine->method('asArray')->willReturn($conditionsTree);

        $conditionsRule = $this->createStub(ConditionsRule::class);
        $conditionsRule->method('loadPost')->willReturnSelf();
        $conditionsRule->method('getConditions')->willReturn($combine);
        $this->conditionsRuleFactory->method('create')->willReturn($conditionsRule);
    }
}
