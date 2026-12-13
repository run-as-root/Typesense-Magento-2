<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Setup\Patch\Data\MoveEmbeddingFieldsSetting;

final class MoveEmbeddingFieldsSettingTest extends TestCase
{
    private const string OLD_PATH = 'run_as_root_typesense/conversational_search/embedding_fields';
    private const string NEW_PATH = 'run_as_root_typesense/semantic_search/embedding_fields';

    private MoveEmbeddingFieldsSetting $sut;

    private function setUpFixture((AdapterInterface&Stub)|null $connection = null): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->with('core_config_data', ['scope', 'scope_id', 'value'])->willReturnSelf();
        $select->method('where')->with('path = ?', self::OLD_PATH)->willReturnSelf();

        $connection ??= $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);

        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->with('core_config_data')->willReturn('core_config_data');

        $this->sut = new MoveEmbeddingFieldsSetting($setup);
    }

    public function test_moves_embedding_fields_of_every_scope(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $this->setUpFixture($connection);

        $connection->method('fetchAll')->willReturn([
            ['scope' => 'default', 'scope_id' => '0', 'value' => 'name,description'],
            ['scope' => 'websites', 'scope_id' => '1', 'value' => 'name'],
            ['scope' => 'stores', 'scope_id' => '3', 'value' => 'name,categories_text'],
        ]);
        $connection->expects(self::once())->method('insertOnDuplicate')->with(
            'core_config_data',
            [
                ['scope' => 'default', 'scope_id' => '0', 'path' => self::NEW_PATH, 'value' => 'name,description'],
                ['scope' => 'websites', 'scope_id' => '1', 'path' => self::NEW_PATH, 'value' => 'name'],
                ['scope' => 'stores', 'scope_id' => '3', 'path' => self::NEW_PATH, 'value' => 'name,categories_text'],
            ],
            ['value'],
        );
        $connection->expects(self::once())->method('delete')
            ->with('core_config_data', ['path = ?' => self::OLD_PATH]);

        $this->sut->apply();
    }

    public function test_nothing_is_written_without_old_rows(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $this->setUpFixture($connection);

        $connection->method('fetchAll')->willReturn([]);
        $connection->expects(self::never())->method('insertOnDuplicate');
        $connection->expects(self::never())->method('delete');

        $this->sut->apply();
    }

    public function test_has_no_dependencies_or_aliases(): void
    {
        $this->setUpFixture();

        self::assertSame([], MoveEmbeddingFieldsSetting::getDependencies());
        self::assertSame([], $this->sut->getAliases());
    }
}
