<?php

declare(strict_types=1);

namespace ADT\ApiLogger\Tests;

use ADT\ApiLogger\ApiLogger;
use ADT\ApiLogger\Tests\Fixtures\TestApiLog;
use ADT\DoctrineComponents\Listeners\TraitIndexListener;
use ADT\LogSanitizer\SensitiveDataSanitizer;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\Tools\SchemaTool;

/** Every test gets its own SQLite file with the table created from the entity. */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
	/** @var array{driver: 'pdo_sqlite', path: string} */
	protected array $dbParams;
	protected Connection $connection;

	protected function setUp(): void
	{
		$this->dbParams = ['driver' => 'pdo_sqlite', 'path' => (string) tempnam(sys_get_temp_dir(), 'api-logger')];
		$this->connection = DriverManager::getConnection($this->dbParams);
		foreach (self::createSchema()->toSql($this->connection->getDatabasePlatform()) as $sql) {
			$this->connection->executeStatement($sql);
		}
	}

	protected function tearDown(): void
	{
		$this->connection->close();
		unlink($this->dbParams['path']);
	}

	protected function createLogger(?SensitiveDataSanitizer $sanitizer = null): ApiLogger
	{
		return new ApiLogger($this->dbParams, $sanitizer ?? new SensitiveDataSanitizer());
	}

	/** @return list<array<string, mixed>> */
	protected function fetchRecords(): array
	{
		return $this->connection->fetchAllAssociative('SELECT * FROM api_log ORDER BY id');
	}

	/** @return array<string, mixed> */
	protected function fetchRecord(): array
	{
		$records = $this->fetchRecords();
		self::assertCount(1, $records);

		return $records[0];
	}

	protected static function createSchema(): Schema
	{
		$config = new Configuration();
		$config->setMetadataDriverImpl(new AttributeDriver([__DIR__ . '/Fixtures']));
		$config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
		// ORM older than 3.5 requires proxies to be configured
		$config->setProxyDir(sys_get_temp_dir());
		$config->setProxyNamespace('Proxies');
		if (method_exists($config, 'enableNativeLazyObjects')) {
			$config->enableNativeLazyObjects(true);
		}

		$eventManager = new EventManager();
		$eventManager->addEventSubscriber(new TraitIndexListener());
		$em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config, $eventManager);

		return (new SchemaTool($em))->getSchemaFromMetadata([$em->getClassMetadata(TestApiLog::class)]);
	}
}
