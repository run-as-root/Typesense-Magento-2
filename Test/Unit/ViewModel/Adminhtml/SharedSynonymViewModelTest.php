<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\ViewModel\Adminhtml;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\ResourceModel\Synonym as SynonymResource;
use RunAsRoot\TypeSense\Model\Synonym\ScopeLabels;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;
use RunAsRoot\TypeSense\Model\Synonym\WordList;
use RunAsRoot\TypeSense\ViewModel\Adminhtml\SharedSynonymViewModel;

final class SharedSynonymViewModelTest extends TestCase
{
    public function test_the_form_shows_the_edited_synonym(): void
    {
        $synonym = $this->createStub(SharedSynonymInterface::class);
        $synonym->method('getType')->willReturn('one-way');
        $synonym->method('getRoot')->willReturn('bottle');
        $synonym->method('getSynonyms')->willReturn(['1,5 l', 'magnum']);
        $synonym->method('getEntityTypes')->willReturn(['product']);
        $synonym->method('getScopes')->willReturn(['websites' => [1], 'stores' => [3, 4]]);

        self::assertSame(
            [
                'type' => 'one-way',
                'root' => 'bottle',
                'synonyms' => '"1,5 l", magnum',
                'entity_types' => ['product'],
                'scopes' => ['websites:1', 'stores:3', 'stores:4'],
            ],
            $this->viewModel($this->createStub(DataPersistorInterface::class))->getFormData($synonym),
        );
    }

    public function test_a_new_synonym_applies_everywhere_by_default(): void
    {
        $formData = $this->viewModel($this->createStub(DataPersistorInterface::class))->getFormData(null);

        self::assertSame('multi', $formData['type']);
        self::assertSame(['product', 'category'], $formData['entity_types']);
        self::assertSame(['default:0'], $formData['scopes']);
    }

    public function test_the_form_keeps_what_a_rejected_save_posted(): void
    {
        $posted = [
            'type' => 'one-way',
            'root' => '',
            'synonyms' => 'a, b',
            'entity_types' => ['category'],
            'scopes' => ['stores:3'],
        ];
        $persistor = $this->createMock(DataPersistorInterface::class);
        $persistor->method('get')->willReturn($posted);
        $persistor->expects(self::once())->method('clear');

        self::assertSame($posted, $this->viewModel($persistor)->getFormData(null));
    }

    private function viewModel(DataPersistorInterface $persistor): SharedSynonymViewModel
    {
        return new SharedSynonymViewModel(
            $this->createStub(SharedSynonymRepositoryInterface::class),
            $this->createStub(SynonymTargetResolver::class),
            $this->createStub(ScopeLabels::class),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(SynonymResource::class),
            new WordList(),
            $persistor,
        );
    }
}
