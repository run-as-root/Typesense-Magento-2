<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Controller\Adminhtml\CategoryVirtualRule;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CategoryVirtualRuleRepositoryInterface;
use RunAsRoot\TypeSense\Controller\Adminhtml\CategoryVirtualRule\Save;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Curation\CategoryMerchandisingSync;
use RunAsRoot\TypeSense\Model\VirtualRule\AllowedAttributeValidator;
use RunAsRoot\TypeSense\Model\VirtualRule\CategoryVirtualRule;
use RunAsRoot\TypeSense\Model\VirtualRule\CategoryVirtualRuleFactory;
use RunAsRoot\TypeSense\Model\VirtualRule\Condition\Combine;
use RunAsRoot\TypeSense\Model\VirtualRule\Condition\ConditionsRule;
use RunAsRoot\TypeSense\Model\VirtualRule\Condition\ConditionsRuleFactory;
use RunAsRoot\TypeSense\Model\VirtualRule\Condition\Product;
use RunAsRoot\TypeSense\Model\VirtualRule\VirtualRuleCacheInvalidator;

final class SaveTest extends TestCase
{
    private Context&Stub $context;
    private JsonFactory&Stub $jsonFactory;
    private Json&Stub $resultJson;
    private CategoryVirtualRuleFactory&Stub $ruleFactory;
    private ConditionsRuleFactory&Stub $conditionsRuleFactory;

    /** @var array<string, mixed> */
    private array $params = [];

    /** @var array<string, mixed>|null Captured argument of the last resultJson->setData() call. */
    private ?array $jsonPayload = null;

    protected function setUp(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn(string $key, $default = null) => $this->params[$key] ?? $default,
        );

        $this->context = $this->createStub(Context::class);
        $this->context->method('getRequest')->willReturn($request);

        $this->resultJson = $this->createStub(Json::class);
        $this->resultJson->method('setData')->willReturnCallback(function (array $data) {
            $this->jsonPayload = $data;

            return $this->resultJson;
        });

        $this->jsonFactory = $this->createStub(JsonFactory::class);
        $this->jsonFactory->method('create')->willReturn($this->resultJson);

        $this->ruleFactory = $this->createStub(CategoryVirtualRuleFactory::class);
        $this->conditionsRuleFactory = $this->createStub(ConditionsRuleFactory::class);
    }

    private function createSubject(
        CategoryVirtualRuleRepositoryInterface $ruleRepository,
        ?VirtualRuleCacheInvalidator $cacheInvalidator = null,
        ?CategoryMerchandisingSync $merchandisingSync = null,
        ?StoreManagerInterface $storeManager = null,
        ?TypeSenseConfigInterface $config = null,
        ?LoggerInterface $logger = null,
    ): Save {
        return new Save(
            $this->context,
            $this->jsonFactory,
            $ruleRepository,
            $this->ruleFactory,
            $this->conditionsRuleFactory,
            $cacheInvalidator ?? $this->createStub(VirtualRuleCacheInvalidator::class),
            $merchandisingSync ?? $this->createStub(CategoryMerchandisingSync::class),
            $storeManager ?? $this->createStub(StoreManagerInterface::class),
            new AllowedAttributeValidator($config ?? $this->createStub(TypeSenseConfigInterface::class)),
            new \RunAsRoot\TypeSense\Model\VirtualRule\ConditionsToFilterByCompiler(
                $this->createStub(\Magento\Eav\Model\Config::class),
            ),
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    public function test_save_persists_rule_with_posted_fields_and_returns_success(): void
    {
        $this->params = [
            'category_id' => 5,
            'store_id' => 1,
            'is_virtual' => 1,
            'virtual_category_root_id' => '10',
            'rule' => ['conditions' => $this->flatConditionsPost()],
        ];

        $conditionsArray = $this->conditionsTree(['sku', 'color']);
        $this->stubParsedConditions($conditionsArray);

        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->with(1)->willReturn(['color']);

        $rule = $this->createMock(CategoryVirtualRule::class);
        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')->with(5, 1)->willReturn(null);
        $this->ruleFactory->method('create')->willReturn($rule);

        $rule->expects(self::once())->method('setCategoryId')->with(5)->willReturnSelf();
        $rule->expects(self::once())->method('setStoreId')->with(1)->willReturnSelf();
        $rule->expects(self::once())->method('setIsVirtual')->with(true)->willReturnSelf();
        $rule->expects(self::once())
            ->method('setConditionsSerialized')
            ->with(json_encode($conditionsArray, JSON_THROW_ON_ERROR))
            ->willReturnSelf();
        $rule->expects(self::once())->method('setVirtualCategoryRootId')->with(10)->willReturnSelf();
        $rule->expects(self::once())->method('setCompiledFilterCache')->with(null)->willReturnSelf();

        $ruleRepository->expects(self::once())->method('save')->with($rule);

        $cacheInvalidator = $this->createMock(VirtualRuleCacheInvalidator::class);
        $cacheInvalidator->method('invalidate')->with(5, 1)->willReturn([]);

        $store = $this->createStub(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(1)->willReturn($store);

        $merchandisingSync = $this->createMock(CategoryMerchandisingSync::class);
        $merchandisingSync->expects(self::once())->method('sync')->with(5, 1, 'default');

        $sut = $this->createSubject($ruleRepository, $cacheInvalidator, $merchandisingSync, $storeManager, $config);
        $sut->execute();

        self::assertSame(['success' => true], $this->jsonPayload);
    }

    public function test_save_syncs_edited_category_and_every_cleared_ancestor(): void
    {
        $this->params = [
            'category_id' => 7,
            'store_id' => 1,
            'rule' => ['conditions' => $this->flatConditionsPost()],
        ];

        $this->stubParsedConditions($this->conditionsTree(['sku']));
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);

        $rule = $this->createStub(CategoryVirtualRule::class);
        $rule->method('setCategoryId')->willReturnSelf();
        $rule->method('setStoreId')->willReturnSelf();
        $rule->method('setIsVirtual')->willReturnSelf();
        $rule->method('setConditionsSerialized')->willReturnSelf();
        $rule->method('setVirtualCategoryRootId')->willReturnSelf();
        $rule->method('setCompiledFilterCache')->willReturnSelf();
        $ruleRepository = $this->createStub(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->method('findByCategoryAndStore')->willReturn($rule);

        // invalidate() reports two ancestors as cleared; the edited category (7) itself never
        // appears here since Save already nulled its own cache before calling invalidate() — see
        // Save::execute()'s docblock. Both must still be synced.
        $cacheInvalidator = $this->createMock(VirtualRuleCacheInvalidator::class);
        $cacheInvalidator->expects(self::once())->method('invalidate')->with(7, 1)->willReturn([9, 12]);

        $store = $this->createStub(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(1)->willReturn($store);

        $syncCalls = [];
        $merchandisingSync = $this->createMock(CategoryMerchandisingSync::class);
        $merchandisingSync->expects(self::exactly(3))
            ->method('sync')
            ->willReturnCallback(function (int $categoryId, int $storeId, string $storeCode) use (&$syncCalls): void {
                $syncCalls[] = [$categoryId, $storeId, $storeCode];
            });

        $sut = $this->createSubject($ruleRepository, $cacheInvalidator, $merchandisingSync, $storeManager, $config);
        $sut->execute();

        self::assertSame([[7, 1, 'default'], [9, 1, 'default'], [12, 1, 'default']], $syncCalls);
    }

    public function test_save_rejects_disallowed_attribute_without_saving(): void
    {
        $this->params = [
            'category_id' => 5,
            'store_id' => 1,
            'rule' => ['conditions' => $this->flatConditionsPost()],
        ];

        $this->stubParsedConditions($this->conditionsTree(['not_an_allowed_attribute']));
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['color']);

        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->expects(self::never())->method('findByCategoryAndStore');
        $ruleRepository->expects(self::never())->method('save');
        $cacheInvalidator = $this->createMock(VirtualRuleCacheInvalidator::class);
        $cacheInvalidator->expects(self::never())->method('invalidate');
        $merchandisingSync = $this->createMock(CategoryMerchandisingSync::class);
        $merchandisingSync->expects(self::never())->method('sync');

        $sut = $this->createSubject(
            ruleRepository: $ruleRepository,
            cacheInvalidator: $cacheInvalidator,
            merchandisingSync: $merchandisingSync,
            config: $config,
        );
        $sut->execute();

        self::assertIsArray($this->jsonPayload);
        self::assertFalse($this->jsonPayload['success']);
        self::assertStringContainsString('not_an_allowed_attribute', $this->jsonPayload['message']);
    }

    public function test_save_rejects_disallowed_attribute_nested_two_levels_deep(): void
    {
        $this->params = [
            'category_id' => 5,
            'store_id' => 1,
            'rule' => ['conditions' => $this->flatConditionsPost()],
        ];

        // combine -> nested combine -> leaf, so a regression that only walks one level of
        // "conditions" would miss the disallowed attribute and wrongly let the save through.
        $conditionsArray = [
            'type' => Combine::class,
            'aggregator' => 'all',
            'value' => '1',
            'conditions' => [
                [
                    'type' => Combine::class,
                    'aggregator' => 'all',
                    'value' => '1',
                    'conditions' => [
                        [
                            'type' => Product::class,
                            'attribute' => 'not_an_allowed_attribute',
                            'operator' => '==',
                            'value' => 'some-value',
                        ],
                    ],
                ],
            ],
        ];
        $this->stubParsedConditions($conditionsArray);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['color']);

        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->expects(self::never())->method('findByCategoryAndStore');
        $ruleRepository->expects(self::never())->method('save');
        $cacheInvalidator = $this->createMock(VirtualRuleCacheInvalidator::class);
        $cacheInvalidator->expects(self::never())->method('invalidate');
        $merchandisingSync = $this->createMock(CategoryMerchandisingSync::class);
        $merchandisingSync->expects(self::never())->method('sync');

        $sut = $this->createSubject(
            ruleRepository: $ruleRepository,
            cacheInvalidator: $cacheInvalidator,
            merchandisingSync: $merchandisingSync,
            config: $config,
        );
        $sut->execute();

        self::assertIsArray($this->jsonPayload);
        self::assertFalse($this->jsonPayload['success']);
        self::assertStringContainsString('not_an_allowed_attribute', $this->jsonPayload['message']);
    }

    public function test_save_returns_error_when_conditions_payload_is_invalid(): void
    {
        $this->params = [
            'category_id' => 5,
            'store_id' => 1,
            'rule' => ['conditions' => $this->flatConditionsPost()],
        ];

        $conditionsRule = $this->createStub(ConditionsRule::class);
        $this->conditionsRuleFactory->method('create')->willReturn($conditionsRule);
        $conditionsRule->method('loadPost')->willThrowException(new \RuntimeException('malformed rule payload'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->expects(self::never())->method('save');
        $merchandisingSync = $this->createMock(CategoryMerchandisingSync::class);
        $merchandisingSync->expects(self::never())->method('sync');

        $sut = $this->createSubject(
            ruleRepository: $ruleRepository,
            merchandisingSync: $merchandisingSync,
            logger: $logger,
        );
        $sut->execute();

        self::assertSame(
            ['success' => false, 'message' => 'Invalid rule conditions payload.'],
            $this->jsonPayload,
        );
    }

    public function test_save_requires_category_id(): void
    {
        $this->params = ['category_id' => 0];

        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->expects(self::never())->method('save');

        $this->createSubject($ruleRepository)->execute();

        self::assertSame(
            ['success' => false, 'message' => 'category_id is required.'],
            $this->jsonPayload,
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
     * @return array<int|string, array<string, string>>
     */
    private function flatConditionsPost(): array
    {
        return [
            '1' => ['type' => Combine::class, 'aggregator' => 'all', 'value' => '1'],
            '1--1' => [
                'type' => Product::class,
                'attribute' => 'sku',
                'operator' => '==',
                'value' => 'some-value',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $conditionsArray
     */
    private function stubParsedConditions(array $conditionsArray): void
    {
        $conditionsRule = $this->createStub(ConditionsRule::class);
        $this->conditionsRuleFactory->method('create')->willReturn($conditionsRule);
        $conditionsRule->method('loadPost')->willReturnSelf();

        $combine = $this->createStub(Combine::class);
        $combine->method('asArray')->willReturn($conditionsArray);
        $conditionsRule->method('getConditions')->willReturn($combine);
    }

    public function test_rejects_an_unsupported_operator_before_persistence(): void
    {
        $this->params = ['category_id' => 5, 'store_id' => 1, 'is_virtual' => 1];
        $this->stubParsedConditions(['attribute' => 'sku', 'operator' => '{}', 'value' => 'shoe']);
        $ruleRepository = $this->createMock(CategoryVirtualRuleRepositoryInterface::class);
        $ruleRepository->expects(self::never())->method('save');
        $this->createSubject($ruleRepository)->execute();
    }
}
