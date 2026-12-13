<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Search;

use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Search\SearchableAttributesProvider;

final class SearchableAttributesProviderTest extends TestCase
{
    private ProductAttributeRepositoryInterface&Stub $attributeRepository;

    protected function setUp(): void
    {
        $this->attributeRepository = $this->createStub(ProductAttributeRepositoryInterface::class);
    }

    private function createSubject(TypeSenseConfigInterface $config): SearchableAttributesProvider
    {
        return new SearchableAttributesProvider(
            $config,
            $this->attributeRepository,
        );
    }

    public function test_options_contain_core_fields_and_additional_attributes_with_labels(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['material', 'ghost']);
        $material = $this->createStub(ProductAttributeInterface::class);
        $material->method('getDefaultFrontendLabel')->willReturn('Material');
        $this->attributeRepository->method('get')->willReturnCallback(
            static fn (string $code) => $code === 'material' ? $material : throw new NoSuchEntityException(),
        );

        $options = $this->createSubject($config)->getOptions();

        self::assertSame('Name', $options['name']);
        self::assertSame('Name (decompounded)', $options['name_decompounded']);
        self::assertSame('Material', $options['material']);
        self::assertSame('ghost', $options['ghost']);
    }

    public function test_weighted_fields_drop_attributes_that_are_not_indexed(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['material']);
        $config->method('getSearchableAttributes')->willReturn([
            ['attribute' => 'name', 'weight' => 10],
            ['attribute' => 'color', 'weight' => 8],
            ['attribute' => 'name_decompounded', 'weight' => 7],
            ['attribute' => 'material', 'weight' => 3],
        ]);

        $sut = $this->createSubject($config);

        self::assertSame(['name' => 10, 'children_text' => 10, 'material' => 3], $sut->getWeightedFields());
    }

    public function test_weighted_fields_keep_name_decompounded_when_decompounding_is_enabled_for_the_store(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('isGermanDecompoundingEnabled')->with(5)->willReturn(true);
        $config->method('getSearchableAttributes')->willReturn([
            ['attribute' => 'name', 'weight' => 10],
            ['attribute' => 'name_decompounded', 'weight' => 7],
        ]);

        $sut = $this->createSubject($config);

        self::assertSame(['name' => 10, 'children_text' => 10, 'name_decompounded' => 7], $sut->getWeightedFields(5));
    }

    public function test_weighted_fields_fall_back_to_name_when_nothing_valid(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('getSearchableAttributes')->willReturn([['attribute' => 'color', 'weight' => 5]]);

        self::assertSame(['name' => 1, 'children_text' => 1], $this->createSubject($config)->getWeightedFields());
    }

    public function test_weighted_fields_keep_first_row_of_duplicate_attribute(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('getSearchableAttributes')->willReturn([
            ['attribute' => 'sku', 'weight' => 9],
            ['attribute' => 'name', 'weight' => 5],
            ['attribute' => 'sku', 'weight' => 2],
        ]);

        $sut = $this->createSubject($config);

        self::assertSame(['sku' => 9, 'name' => 5, 'children_text' => 5], $sut->getWeightedFields());
    }

    public function test_children_text_keeps_its_configured_weight(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('getSearchableAttributes')->willReturn([
            ['attribute' => 'name', 'weight' => 10],
            ['attribute' => 'sku', 'weight' => 9],
            ['attribute' => 'children_text', 'weight' => 2],
        ]);

        $sut = $this->createSubject($config);

        self::assertSame(['name' => 10, 'sku' => 9, 'children_text' => 2], $sut->getWeightedFields());
    }

    public function test_children_text_gets_the_lowest_weight_when_name_is_not_searched(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('getSearchableAttributes')->willReturn([
            ['attribute' => 'sku', 'weight' => 9],
            ['attribute' => 'description', 'weight' => 3],
        ]);

        $sut = $this->createSubject($config);

        self::assertSame(['sku' => 9, 'description' => 3, 'children_text' => 3], $sut->getWeightedFields());
    }

    public function test_children_text_is_offered_as_a_searchable_attribute(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);

        self::assertSame('Child Products', $this->createSubject($config)->getOptions()['children_text']);
    }

    public function test_extra_field_is_an_option(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $sut = new SearchableAttributesProvider($config, $this->attributeRepository, ['product_name' => 'Short Name']);

        self::assertSame('Short Name', $sut->getOptions()['product_name']);
    }

    public function test_extra_field_with_weight_is_queried(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('getSearchableAttributes')->willReturn([['attribute' => 'product_name', 'weight' => 10]]);
        $sut = new SearchableAttributesProvider($config, $this->attributeRepository, ['product_name' => 'Short Name']);

        self::assertSame(10, $sut->getWeightedFields()['product_name']);
    }
}
