<?php

namespace MageSuite\Navigation\Test\Unit\Migration;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\ResourceConnection\ConfigInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Model\ResourceModel\Type\Db\ConnectionFactoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageSuite\Navigation\Migration\AddIncludeInMobileDefaultValue;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 3) . '/Migration/AddIncludeInMobileDefaultValue.php';

class AddIncludeInMobileDefaultValueTest extends TestCase
{
    public function testItUsesConfiguredTablePrefix()
    {
        $this->assertMigrationTables('m2_');
    }

    public function testItSupportsAnEmptyTablePrefix()
    {
        $this->assertMigrationTables('');
    }

    public function testItUsesMappedTableNames()
    {
        $this->assertMigrationTables('m2_', [
            'catalog_category_entity' => 'mapped_category',
            'catalog_category_entity_int' => 'mapped_category_int',
        ]);
    }

    private function assertMigrationTables($prefix, array $mappedTables = [])
    {
        $queries = [];
        $connection = $this->getMockBuilder(Mysql::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['query'])
            ->getMock();
        $connection->expects($this->exactly(2))->method('query')->willReturnCallback(
            function ($query) use (&$queries) {
                $queries[] = $query;
                return null;
            }
        );

        $config = $this->createStub(ConfigInterface::class);
        $config->method('getConnectionName')->willReturn('default');
        $deploymentConfig = $this->createStub(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnMap([
            ['db/connection/default', null, ['dbname' => 'navigation_test']],
            ['db/table_prefix', null, $prefix],
        ]);
        $connectionFactory = $this->createStub(ConnectionFactoryInterface::class);
        $connectionFactory->method('create')->willReturn($connection);
        $resourceConnection = new ResourceConnection($config, $connectionFactory, $deploymentConfig);
        foreach ($mappedTables as $table => $mappedTable) {
            $resourceConnection->setMappedTableName($table, $mappedTable);
        }

        $metadata = $this->createStub(EntityMetadataInterface::class);
        $metadata->method('getLinkField')->willReturn('entity_id');
        $metadataPool = $this->createMock(MetadataPool::class);
        $metadataPool->expects($this->once())->method('getMetadata')->with(CategoryInterface::class)->willReturn($metadata);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects($this->once())->method('getStores')->with(true)->willReturn([1 => null, 0 => null]);

        $migration = new AddIncludeInMobileDefaultValue(
            $resourceConnection,
            $storeManager,
            $metadataPool,
            new NullLogger()
        );
        $migration->execute(244, 69);

        $entityTable = $mappedTables['catalog_category_entity'] ?? $prefix . 'catalog_category_entity';
        $intTable = $mappedTables['catalog_category_entity_int'] ?? $prefix . 'catalog_category_entity_int';
        foreach ($queries as $storeId => $query) {
            $this->assertStringContainsString("INSERT IGNORE INTO $intTable (", $query);
            $this->assertStringContainsString("FROM $entityTable AS category", $query);
            $this->assertStringContainsString("LEFT JOIN $intTable AS category_int", $query);
            $this->assertStringContainsString('244 AS attribute_id', $query);
            $this->assertStringContainsString("$storeId AS store_id", $query);
            $this->assertStringContainsString("WHERE category_int.attribute_id = 69 AND store_id = $storeId;", $query);
        }
    }
}
