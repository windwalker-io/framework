<?php

declare(strict_types=1);

namespace Windwalker\Database\Test\Platform;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use Windwalker\Database\Platform\MySQLPlatform;
use Windwalker\Database\Test\AbstractDatabaseTestCase;
use Windwalker\Database\Test\Reseter\AbstractReseter;

/**
 * The AbstractPlatformTest class.
 */
abstract class AbstractPlatformTestCase extends AbstractDatabaseTestCase
{
    /**
     * @var  MySQLPlatform
     */
    protected $instance;

    #[Before]
    protected function initializePlatform(): void
    {
        $this->instance = static::$db->getPlatform();
    }

    /**
     * Method to test start().
     *
     * @return  void
     */
    #[Test]
    public function transactionCommit(): void
    {
        $reseter = AbstractReseter::create(static::$platform);
        $reseter->clearAllTables(static::$baseConn, static::$dbname);

        self::importFromFile(__DIR__ . '/../stub/' . static::platformName() . '.sql');

        $table = '#__flower';

        $sql = "INSERT INTO {$table} (title, meaning, params) VALUES ('A', '', ''), ('B', '', ''), ('C', '', '')";

        $tran = $this->instance->transactionStart();

        self::assertTrue($this->instance->isInTransaction());

        static::$db->execute($sql);

        $this->instance->transactionCommit();

        self::assertFalse($this->instance->isInTransaction());

        $result = static::$db->prepare('SELECT title FROM #__flower WHERE title = \'A\'')->result();

        $this->assertEquals('A', $result);
    }

    /**
     * testTransactionNested
     *
     * @return  void
     */
    #[Test]
    public function transactionNested(): void
    {
        $table = '#__flower';

        // Level 1
        $sql = "INSERT INTO {$table} (title, meaning, params) VALUES ('D', '', '')";

        $tran = $this->instance->transactionStart();

        self::assertTrue($this->instance->isInTransaction());

        static::$db->execute($sql);

        // Level 2
        $sql = "INSERT INTO {$table} (title, meaning, params) VALUES ('E', '', '')";

        $tran = $this->instance->transactionStart();

        self::assertTrue($this->instance->isInTransaction());

        static::$db->execute($sql);

        $this->instance->transactionRollback();
        $this->instance->transactionCommit();

        self::assertFalse($this->instance->isInTransaction());

        $result = static::$db->prepare('SELECT title FROM #__flower WHERE title = \'D\'')->result();
        $this->assertEquals('D', $result);

        $result2 = static::$db->prepare('SELECT title FROM #__flower WHERE title = \'E\'')->result();
        $this->assertNotEquals('E', $result2);

        // An inner commit must not commit the outer transaction.
        $this->instance->transactionStart();
        $this->instance->transactionStart();
        static::$db->execute("INSERT INTO {$table} (title, meaning, params) VALUES ('F', '', '')");
        $this->instance->transactionCommit();
        $this->instance->transactionRollback();

        self::assertFalse($this->instance->isInTransaction());
        self::assertEmpty(static::$db->prepare('SELECT title FROM #__flower WHERE title = \'F\'')->result());

        static::dropAllTables();
        static::setupDatabase();
    }

    #[Test]
    public function getCurrentDatabase(): void
    {
        self::assertEquals(
            self::$db->getDriver()->getOption('dbname'),
            $this->instance->getCurrentDatabase()
        );
    }

    #[Test]
    public function createDropDatabase(): void
    {
        if (in_array('hello', $this->instance->listDatabases(), true)) {
            $this->instance->dropDatabase('hello');
        }

        $this->instance->createDatabase('hello');

        self::assertContains(
            'hello',
            $this->instance->listDatabases()
        );

        $this->instance->dropDatabase('hello');
    }

    #[Test]
    public function createDropSchema(): void
    {
        if (in_array('hello', $this->instance->listSchemas(), true)) {
            $this->instance->dropSchema('hello', []);
        }

        $this->instance->createSchema('hello');

        self::assertContains(
            'hello',
            $this->instance->listSchemas()
        );

        $this->instance->dropSchema('hello', []);
    }

    /**
     * @inheritDoc
     */
    protected static function setupDatabase(): void
    {
        self::importFromFile(__DIR__ . '/../stub/metadata/' . static::platformName() . '.sql');
    }

    protected static function dropAllTables(): void
    {
        foreach (static::$db->getSchemaManager()->getTables() as $table) {
            static::$db->getSchemaManager()->getTable($table->tableName)->drop();
        }
    }
}
