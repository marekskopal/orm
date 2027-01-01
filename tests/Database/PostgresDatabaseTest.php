<?php

declare(strict_types=1);

namespace MarekSkopal\ORM\Tests\Database;

use InvalidArgumentException;
use MarekSkopal\ORM\Database\AbstractDatabase;
use MarekSkopal\ORM\Database\PostgresDatabase;
use MarekSkopal\ORM\Utils\QuoteUtils;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversClass(PostgresDatabase::class)]
#[UsesClass(AbstractDatabase::class)]
#[UsesClass(QuoteUtils::class)]
final class PostgresDatabaseTest extends TestCase
{
    public function testGetDsn(): void
    {
        $database = $this->createDatabase();

        $reflectionClass = new ReflectionClass(PostgresDatabase::class);
        /** @var string $dsn */
        $dsn = $reflectionClass->getMethod('getDsn')->invoke($database);

        self::assertSame('pgsql:host=localhost;port=5432;dbname=orm', $dsn);
    }

    public function testGetOptionsDisablesEmulatedPrepares(): void
    {
        $database = $this->createDatabase();

        $reflectionClass = new ReflectionClass(PostgresDatabase::class);
        /** @var array<int, mixed> $options */
        $options = $reflectionClass->getMethod('getOptions')->invoke($database);

        self::assertFalse($options[PDO::ATTR_EMULATE_PREPARES]);
        self::assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE]);
    }

    #[TestWith(['localhost;port=1', 'orm'])]
    #[TestWith(['localhost', 'orm;host=example.com'])]
    #[TestWith(['localhost', 'orm host=example.com'])]
    #[TestWith(['localhost', "orm\thost=example.com"])]
    #[TestWith(['localhost', "orm'"])]
    #[TestWith(['localhost', 'orm\\'])]
    public function testDsnParametersCannotBeInjected(string $host, string $database): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PostgresDatabase($host, 'user', 'password', $database);
    }

    public function testConstructorAcceptsSocketDirectory(): void
    {
        $database = new PostgresDatabase('/var/run/postgresql', 'user', 'password', 'orm_test-1');

        self::assertSame(
            'pgsql:host=/var/run/postgresql;port=5432;dbname=orm_test-1',
            new ReflectionClass(PostgresDatabase::class)->getMethod('getDsn')->invoke($database),
        );
    }

    public function testGetIdentifierQuoteChar(): void
    {
        self::assertSame('"', $this->createDatabase()->getIdentifierQuoteChar());
    }

    public function testGetInsertReturningClause(): void
    {
        self::assertSame('RETURNING "id"', $this->createDatabase()->getInsertReturningClause('id'));
    }

    /**
     * The constructor connects immediately, so the instance is created without
     * the constructor and the readonly properties are initialized via reflection.
     */
    private function createDatabase(): PostgresDatabase
    {
        $reflectionClass = new ReflectionClass(PostgresDatabase::class);
        $database = $reflectionClass->newInstanceWithoutConstructor();

        $reflectionClass->getProperty('host')->setValue($database, 'localhost');
        $reflectionClass->getProperty('database')->setValue($database, 'orm');
        $reflectionClass->getProperty('port')->setValue($database, 5432);

        return $database;
    }
}
