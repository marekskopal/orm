<?php

declare(strict_types=1);

namespace MarekSkopal\ORM\Tests;

use DateTimeImmutable;
use MarekSkopal\ORM\Attribute\Column;
use MarekSkopal\ORM\Attribute\ColumnEnum;
use MarekSkopal\ORM\Attribute\Entity;
use MarekSkopal\ORM\Attribute\ForeignKey;
use MarekSkopal\ORM\Attribute\ManyToMany;
use MarekSkopal\ORM\Attribute\ManyToOne;
use MarekSkopal\ORM\Attribute\OneToMany;
use MarekSkopal\ORM\Attribute\OneToOne;
use MarekSkopal\ORM\Database\AbstractDatabase;
use MarekSkopal\ORM\Database\SqliteDatabase;
use MarekSkopal\ORM\Entity\IdentityMap;
use MarekSkopal\ORM\Exception\ConstrainException;
use MarekSkopal\ORM\Exception\ExceptionFactory;
use MarekSkopal\ORM\Exception\QueryException;
use MarekSkopal\ORM\Exception\TransactionException;
use MarekSkopal\ORM\Mapper\Collection;
use MarekSkopal\ORM\Mapper\ExtensionMapperProvider;
use MarekSkopal\ORM\ORM;
use MarekSkopal\ORM\Query\Delete;
use MarekSkopal\ORM\Query\Expression\RawExpression;
use MarekSkopal\ORM\Query\Factory\DeleteFactory;
use MarekSkopal\ORM\Query\Factory\InsertFactory;
use MarekSkopal\ORM\Query\Factory\SelectFactory;
use MarekSkopal\ORM\Query\Factory\UpdateFactory;
use MarekSkopal\ORM\Query\Insert;
use MarekSkopal\ORM\Query\Model\Join;
use MarekSkopal\ORM\Query\QueryProvider;
use MarekSkopal\ORM\Query\Select;
use MarekSkopal\ORM\Query\Update;
use MarekSkopal\ORM\Query\Where\WhereBuilder;
use MarekSkopal\ORM\Relation\RelationResolver;
use MarekSkopal\ORM\Repository\AbstractRepository;
use MarekSkopal\ORM\Schema\Builder\ClassScanner\ClassScanner;
use MarekSkopal\ORM\Schema\Builder\ColumnSchemaFactory;
use MarekSkopal\ORM\Schema\Builder\EntitySchemaFactory;
use MarekSkopal\ORM\Schema\Builder\SchemaBuilder;
use MarekSkopal\ORM\Schema\ColumnSchema;
use MarekSkopal\ORM\Schema\Compiler\CodeExporter;
use MarekSkopal\ORM\Schema\Compiler\ExtractorGenerator;
use MarekSkopal\ORM\Schema\Compiler\HydratorGenerator;
use MarekSkopal\ORM\Schema\Compiler\NormalizerGenerator;
use MarekSkopal\ORM\Schema\Compiler\SchemaCompiler;
use MarekSkopal\ORM\Schema\EntitySchema;
use MarekSkopal\ORM\Schema\Enum\PropertyTypeEnum;
use MarekSkopal\ORM\Schema\Provider\SchemaProvider;
use MarekSkopal\ORM\Schema\Schema;
use MarekSkopal\ORM\Tests\Fixtures\Entity\AddressWithUsersFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\ArticleFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\AuthorFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\CategoryFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\Enum\UserTypeEnum;
use MarekSkopal\ORM\Tests\Fixtures\Entity\PostFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\ProfileFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\TagFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\UserFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\UserWithAddressFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\UserWithAddressIdFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\UserWithProfileFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\UserWithTagsFixture;
use MarekSkopal\ORM\Transaction\TransactionProvider;
use MarekSkopal\ORM\UnitOfWork\UnitOfWork;
use MarekSkopal\ORM\Utils\CaseUtils;
use MarekSkopal\ORM\Utils\NameUtils;
use MarekSkopal\ORM\Utils\QuoteUtils;
use MarekSkopal\ORM\Utils\ValidationUtils;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversClass(ORM::class)]
#[UsesClass(TransactionProvider::class)]
#[UsesClass(TransactionException::class)]
#[UsesClass(Column::class)]
#[UsesClass(ColumnEnum::class)]
#[UsesClass(Entity::class)]
#[UsesClass(ForeignKey::class)]
#[UsesClass(ManyToMany::class)]
#[UsesClass(ManyToOne::class)]
#[UsesClass(OneToOne::class)]
#[UsesClass(AbstractDatabase::class)]
#[UsesClass(SqliteDatabase::class)]
#[UsesClass(IdentityMap::class)]
#[UsesClass(QueryProvider::class)]
#[UsesClass(Select::class)]
#[UsesClass(SelectFactory::class)]
#[UsesClass(InsertFactory::class)]
#[UsesClass(Insert::class)]
#[UsesClass(UpdateFactory::class)]
#[UsesClass(Update::class)]
#[UsesClass(DeleteFactory::class)]
#[UsesClass(Delete::class)]
#[UsesClass(AbstractRepository::class)]
#[UsesClass(ColumnSchemaFactory::class)]
#[UsesClass(EntitySchemaFactory::class)]
#[UsesClass(SchemaBuilder::class)]
#[UsesClass(ColumnSchema::class)]
#[UsesClass(EntitySchema::class)]
#[UsesClass(PropertyTypeEnum::class)]
#[UsesClass(Schema::class)]
#[UsesClass(SchemaProvider::class)]
#[UsesClass(CaseUtils::class)]
#[UsesClass(ClassScanner::class)]
#[UsesClass(NameUtils::class)]
#[UsesClass(ValidationUtils::class)]
#[UsesClass(OneToMany::class)]
#[UsesClass(WhereBuilder::class)]
#[UsesClass(Collection::class)]
#[UsesClass(RelationResolver::class)]
#[UsesClass(SchemaCompiler::class)]
#[UsesClass(HydratorGenerator::class)]
#[UsesClass(ExtractorGenerator::class)]
#[UsesClass(CodeExporter::class)]
#[UsesClass(ExtensionMapperProvider::class)]
#[UsesClass(RawExpression::class)]
#[UsesClass(Join::class)]
#[UsesClass(NormalizerGenerator::class)]
#[UsesClass(UnitOfWork::class)]
#[UsesClass(QuoteUtils::class)]
#[UsesClass(ExceptionFactory::class)]
#[UsesClass(QueryException::class)]
#[UsesClass(ConstrainException::class)]
final class IntegrationTest extends TestCase
{
    public function testSelectEntity(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserFixture::class);

        $userById = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserFixture::class, $userById);
        self::assertEquals(1, $userById->id);

        $userByFirstName = $repository->findOne(['first_name' => 'Jane']);
        self::assertInstanceOf(UserFixture::class, $userByFirstName);
        self::assertEquals(2, $userByFirstName->id);

        // Property names resolve to their mapped columns, both bare and in ORDER BY.
        $userByPropertyName = $repository->findOne(['firstName' => 'Jane']);
        self::assertSame($userByFirstName, $userByPropertyName);
        $usersByFirstName = $repository->select()->orderBy('firstName')->fetchAll();
        self::assertSame([2, 1], array_map(static fn(UserFixture $user): int => $user->id, $usersByFirstName));

        $userNotFound = $repository->findOne(['id' => 3]);
        self::assertNull($userNotFound);

        $users = $repository->findAll();
        self::assertCount(2, $users);

        $inactiveUser = $repository->findOne(['is_active' => false]);
        self::assertInstanceOf(UserFixture::class, $inactiveUser);
        self::assertSame(2, $inactiveUser->id);

        $activeUser = $repository->findOne(['is_active' => true]);
        self::assertInstanceOf(UserFixture::class, $activeUser);
        self::assertSame(1, $activeUser->id);

        $userWithoutMiddleName = $repository->findOne(['middle_name' => null]);
        self::assertInstanceOf(UserFixture::class, $userWithoutMiddleName);
        self::assertSame(1, $userWithoutMiddleName->id);

        $userWithMiddleName = $repository->findOne(['middle_name', '!=', null]);
        self::assertInstanceOf(UserFixture::class, $userWithMiddleName);
        self::assertSame(2, $userWithMiddleName->id);

        self::assertCount(0, $repository->findAll(['id', 'IN', []]));
        self::assertCount(2, $repository->findAll(['id', 'NOT IN', []]));

        $usersByOr = $repository->select()->where(['id' => 1])->orWhere(['firstName' => 'Jane'])->fetchAll();
        self::assertCount(2, $usersByOr);

        $usersByOrAndWhere = $repository->select()
            ->where(['firstName' => 'John'])
            ->orWhere(['firstName' => 'Jane'])
            ->where(['id' => 1])
            ->fetchAll();
        self::assertCount(1, $usersByOrAndWhere);
        self::assertSame(1, $usersByOrAndWhere[0]->id);

        $usersByNested = $repository->select()->where(['is_active' => true])->where(static function (WhereBuilder $where): void {
            $where->where(['firstName' => 'John'])->orWhere(['firstName' => 'Jane']);
        })->fetchAll();
        self::assertCount(1, $usersByNested);
        self::assertSame(1, $usersByNested[0]->id);

        // count() and fetchOne() must not change the builder for later calls.
        $select = $repository->select()->orderBy('id');
        self::assertSame(2, $select->count());
        self::assertCount(2, $select->fetchAll());
        $firstUser = $select->fetchOne();
        self::assertInstanceOf(UserFixture::class, $firstUser);
        self::assertSame(1, $firstUser->id);
        self::assertCount(2, $select->fetchAll());
        self::assertNotNull($select->fetchAssocOne());
        self::assertCount(2, $select->fetchAssocAll());

        // fetchAll() returns a list that can be traversed more than once.
        $fetchedUsers = $select->fetchAll();
        $firstPass = [];
        foreach ($fetchedUsers as $fetchedUser) {
            $firstPass[] = $fetchedUser->id;
        }
        $secondPass = [];
        foreach ($fetchedUsers as $fetchedUser) {
            $secondPass[] = $fetchedUser->id;
        }
        self::assertSame([1, 2], $firstPass);
        self::assertSame($firstPass, $secondPass);

        // iterate() and iterateAssoc() stream the same rows as one-shot generators.
        $streamedIds = [];
        foreach ($select->iterate() as $streamedUser) {
            $streamedIds[] = $streamedUser->id;
        }
        self::assertSame([1, 2], $streamedIds);
        self::assertSame([1, 2], array_column(iterator_to_array($select->iterateAssoc(), false), 'id'));

        // count() ignores LIMIT / OFFSET, which would otherwise hide the single count row.
        self::assertSame(2, $repository->select()->limit(1)->offset(5)->count());
        self::assertSame(1, $repository->select()->where(['is_active' => true])->count());
    }

    public function testSelectEntityRelationManyToOne(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users_with_address.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserWithAddressFixture::class);

        $userById = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithAddressFixture::class, $userById);
        self::assertEquals(1, $userById->id);

        $address = $userById->address;
        /** @phpstan-ignore-next-line staticMethod.alreadyNarrowedType */
        self::assertInstanceOf(AddressWithUsersFixture::class, $address);
        self::assertEquals(1, $address->id);
    }

    public function testManyToOneProxyPrimaryKeyReadDoesNotInitializeProxy(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users_with_address.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserWithAddressFixture::class);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithAddressFixture::class, $user);

        $address = $user->address;
        $reflection = new ReflectionClass(AddressWithUsersFixture::class);
        self::assertTrue($reflection->isUninitializedLazyObject($address));

        // The primary key is seeded on the proxy, so reading it must not trigger a query.
        self::assertSame(1, $address->id);
        self::assertTrue($reflection->isUninitializedLazyObject($address));

        // Reading any other property initializes the proxy.
        self::assertSame('Springfield', $address->city);
        self::assertFalse($reflection->isUninitializedLazyObject($address));
    }

    public function testPersistDoesNotInitializeManyToOneProxy(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users_with_address.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserWithAddressFixture::class);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithAddressFixture::class, $user);

        // Updating the user maps its address foreign key column from the relation
        // property; the seeded primary key must be used instead of loading the address.
        $user->firstName = 'Johnny';
        $repository->persist($user);

        $reflection = new ReflectionClass(AddressWithUsersFixture::class);
        self::assertTrue($reflection->isUninitializedLazyObject($user->address));

        $orm->getIdentityMap()->clear();
        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithAddressFixture::class, $user);
        self::assertSame('Johnny', $user->firstName);
        self::assertSame(1, $user->address->id);
    }

    public function testSelectWithEagerLoadsManyToOne(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users_with_address.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserWithAddressFixture::class);

        $orm->getIdentityMap()->clear();
        $users = $repository->select()->with('address')->fetchAll();
        self::assertCount(2, $users);

        // Eager loading must populate the identity map before per-entity hydration,
        // so the related Address is the cached real entity (not a lazy proxy).
        $cachedAddress1 = $orm->getIdentityMap()->get(AddressWithUsersFixture::class, 1);
        $cachedAddress2 = $orm->getIdentityMap()->get(AddressWithUsersFixture::class, 2);
        self::assertInstanceOf(AddressWithUsersFixture::class, $cachedAddress1);
        self::assertInstanceOf(AddressWithUsersFixture::class, $cachedAddress2);
        self::assertSame($cachedAddress1, $users[0]->address);
        self::assertSame($cachedAddress2, $users[1]->address);
        self::assertSame('Springfield', $users[0]->address->city);
        self::assertSame('Shelbyville', $users[1]->address->city);

        // iterate() with eager loading buffers rows, preloads relations, then yields the same entities.
        $orm->getIdentityMap()->clear();
        $streamedUsers = iterator_to_array($repository->select()->with('address')->iterate(), false);
        self::assertCount(2, $streamedUsers);
        self::assertInstanceOf(
            AddressWithUsersFixture::class,
            $orm->getIdentityMap()->get(AddressWithUsersFixture::class, 1),
        );
        self::assertSame('Springfield', $streamedUsers[0]->address->city);
    }

    public function testSelectEntityRelationOneToMany(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users_with_address.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(AddressWithUsersFixture::class);

        $address = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(AddressWithUsersFixture::class, $address);
        self::assertEquals(1, count($address->users));
        self::assertEquals(1, $address->users[0]->id);
    }

    public function testInsertEntity(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserFixture::class);

        $user = UserFixture::create();

        $repository->persist($user);

        self::assertSame(3, $user->id);

        $users = $repository->findAll();
        self::assertCount(3, $users);
    }

    public function testDeleteEntity(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserFixture::class);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserFixture::class, $user);
        $repository->delete($user);

        $users = $repository->findAll();
        self::assertCount(1, $users);
        self::assertSame(2, $users[0]->id);
    }

    public function testTransactionCommit(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserFixture::class);

        $orm->getTransactionProvider()->transaction(function () use ($repository): void {
            $repository->persist(UserFixture::create(firstName: 'Alice'));
            $repository->persist(UserFixture::create(firstName: 'Bob'));
        });

        $users = $repository->findAll();
        self::assertCount(4, $users);
    }

    public function testTransactionRollback(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserFixture::class);

        try {
            $orm->getTransactionProvider()->transaction(function () use ($repository): void {
                $repository->persist(UserFixture::create(firstName: 'Alice'));

                throw new \RuntimeException('Something went wrong');
            });
        } catch (\RuntimeException) {
            // Expected exception, transaction should have been rolled back
        }

        $users = $repository->findAll();
        self::assertCount(2, $users);
    }

    public function testTransactionNestedThrows(): void
    {
        $database = new SqliteDatabase(':memory:');

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        $this->expectException(TransactionException::class);

        $orm->getTransactionProvider()->transaction(function () use ($orm): void {
            $orm->getTransactionProvider()->transaction(function (): void {
            });
        });
    }

    public function testUpdateEntity(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserFixture::class);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserFixture::class, $user);
        $user->firstName = 'Jane';
        $repository->persist($user);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserFixture::class, $user);
        self::assertSame('Jane', $user->firstName);
    }

    public function testSelectEntityRelationOneToOne(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_one_to_one.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_one_to_one.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserWithProfileFixture::class);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithProfileFixture::class, $user);
        self::assertSame('John', $user->name);

        $profile = $user->profile;
        /** @phpstan-ignore-next-line staticMethod.alreadyNarrowedType */
        self::assertInstanceOf(ProfileFixture::class, $profile);
        self::assertSame(1, $profile->id);
        self::assertSame('Hello, I am John', $profile->bio);
    }

    public function testSelectEntityRelationOneToOneInverse(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_one_to_one.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_one_to_one.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(ProfileFixture::class);

        $profile = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(ProfileFixture::class, $profile);
        self::assertSame('Hello, I am John', $profile->bio);

        $user = $profile->user;
        self::assertInstanceOf(UserWithProfileFixture::class, $user);
        self::assertSame(1, $user->id);
        self::assertSame('John', $user->name);
    }

    public function testSelectEntityRelationManyToMany(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_many_to_many.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_many_to_many.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserWithTagsFixture::class);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithTagsFixture::class, $user);
        self::assertSame('John', $user->name);

        $tags = $user->tags;
        /** @phpstan-ignore-next-line staticMethod.alreadyNarrowedType */
        self::assertInstanceOf(Collection::class, $tags);
        self::assertCount(2, $tags);
        /** @phpstan-ignore-next-line staticMethod.alreadyNarrowedType */
        self::assertInstanceOf(TagFixture::class, $tags[0]);
        self::assertSame('php', $tags[0]->name);
        self::assertSame('orm', $tags[1]->name);
    }

    public function testSelectEntityRelationManyToManyInverse(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_many_to_many.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_many_to_many.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(TagFixture::class);

        $tag = $repository->findOne(['id' => 2]);
        self::assertInstanceOf(TagFixture::class, $tag);
        self::assertSame('orm', $tag->name);

        $users = $tag->users;
        /** @phpstan-ignore-next-line staticMethod.alreadyNarrowedType */
        self::assertInstanceOf(Collection::class, $users);
        self::assertCount(2, $users);
        /** @phpstan-ignore-next-line staticMethod.alreadyNarrowedType */
        self::assertInstanceOf(UserWithTagsFixture::class, $users[0]);
        self::assertSame('John', $users[0]->name);
        self::assertSame('Jane', $users[1]->name);
    }

    private function createCascadeOrm(): ORM
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_cascade.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_cascade.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        return $orm;
    }

    public function testCascadePersistOneToMany(): void
    {
        $orm = $this->createCascadeOrm();
        $authorRepository = $orm->getRepository(AuthorFixture::class);
        $postRepository = $orm->getRepository(PostFixture::class);

        $post1 = new PostFixture('First Post', new AuthorFixture('', new Collection()));
        $post2 = new PostFixture('Second Post', new AuthorFixture('', new Collection()));
        $author = new AuthorFixture('John', new Collection([$post1, $post2]));
        $post1->author = $author;
        $post2->author = $author;

        $authorRepository->persist($author);

        self::assertSame(1, $author->id);
        self::assertSame(1, $post1->id);
        self::assertSame(2, $post2->id);

        $posts = $postRepository->findAll();
        self::assertCount(2, $posts);
    }

    public function testPersistEntityWithCustomPrimaryColumnName(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_articles.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_articles.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(ArticleFixture::class);

        $article = new ArticleFixture('First Article');
        $repository->persist($article);

        self::assertSame(1, $article->id);

        // Second persist must update the existing row, not insert a new one.
        $article->title = 'Updated Article';
        $repository->persist($article);

        $orm->getIdentityMap()->clear();
        $articles = $repository->findAll();
        self::assertCount(1, $articles);
        self::assertSame('Updated Article', $articles[0]->title);
    }

    public function testCascadeRemoveOneToMany(): void
    {
        $orm = $this->createCascadeOrm();
        $authorRepository = $orm->getRepository(AuthorFixture::class);
        $postRepository = $orm->getRepository(PostFixture::class);

        $post1 = new PostFixture('First Post', new AuthorFixture('', new Collection()));
        $post2 = new PostFixture('Second Post', new AuthorFixture('', new Collection()));
        $author = new AuthorFixture('John', new Collection([$post1, $post2]));
        $post1->author = $author;
        $post2->author = $author;

        $authorRepository->persist($author);

        // Reload to get initialized collection
        $orm->getIdentityMap()->clear();
        $author = $authorRepository->findOne(['id' => 1]);
        self::assertInstanceOf(AuthorFixture::class, $author);

        $authorRepository->delete($author);

        self::assertCount(0, $authorRepository->findAll());
        self::assertCount(0, $postRepository->findAll());
    }

    public function testPersistSkipsUninitializedOneToManyCollection(): void
    {
        $orm = $this->createCascadeOrm();
        $authorRepository = $orm->getRepository(AuthorFixture::class);

        $post1 = new PostFixture('First Post', new AuthorFixture('', new Collection()));
        $author = new AuthorFixture('John', new Collection([$post1]));
        $post1->author = $author;
        $authorRepository->persist($author);

        $orm->getIdentityMap()->clear();
        $author = $authorRepository->findOne(['id' => 1]);
        self::assertInstanceOf(AuthorFixture::class, $author);

        $author->name = 'Johnny';
        $authorRepository->persist($author);

        // The posts collection was never accessed, so persisting the author
        // must not load it (and must not rewrite the unchanged posts).
        self::assertFalse($author->posts->isInitialized());

        $orm->getIdentityMap()->clear();
        $author = $authorRepository->findOne(['id' => 1]);
        self::assertInstanceOf(AuthorFixture::class, $author);
        self::assertSame('Johnny', $author->name);
        self::assertCount(1, $author->posts);
    }

    public function testPersistCascadesInitializedOneToManyCollection(): void
    {
        $orm = $this->createCascadeOrm();
        $authorRepository = $orm->getRepository(AuthorFixture::class);
        $postRepository = $orm->getRepository(PostFixture::class);

        $post1 = new PostFixture('First Post', new AuthorFixture('', new Collection()));
        $author = new AuthorFixture('John', new Collection([$post1]));
        $post1->author = $author;
        $authorRepository->persist($author);

        $orm->getIdentityMap()->clear();
        $author = $authorRepository->findOne(['id' => 1]);
        self::assertInstanceOf(AuthorFixture::class, $author);

        $author->posts[0]->title = 'Updated Post';
        $authorRepository->persist($author);

        $orm->getIdentityMap()->clear();
        $post = $postRepository->findOne(['id' => 1]);
        self::assertInstanceOf(PostFixture::class, $post);
        self::assertSame('Updated Post', $post->title);
    }

    public function testPersistSkipsUninitializedManyToOneProxy(): void
    {
        $orm = $this->createCascadeOrm();
        $authorRepository = $orm->getRepository(AuthorFixture::class);
        $postRepository = $orm->getRepository(PostFixture::class);

        $post1 = new PostFixture('First Post', new AuthorFixture('', new Collection()));
        $author = new AuthorFixture('John', new Collection([$post1]));
        $post1->author = $author;
        $authorRepository->persist($author);

        $orm->getIdentityMap()->clear();
        $post = $postRepository->findOne(['id' => 1]);
        self::assertInstanceOf(PostFixture::class, $post);

        $post->title = 'Updated Post';
        $postRepository->persist($post);

        // The author proxy was never accessed, so the cascade must not initialize it.
        self::assertTrue(new ReflectionClass(AuthorFixture::class)->isUninitializedLazyObject($post->author));

        $orm->getIdentityMap()->clear();
        $post = $postRepository->findOne(['id' => 1]);
        self::assertInstanceOf(PostFixture::class, $post);
        self::assertSame('Updated Post', $post->title);
        self::assertSame(1, $post->author->id);
    }

    private function createManyToManyOrm(): ORM
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_many_to_many.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_many_to_many.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        return $orm;
    }

    public function testPersistSkipsUninitializedManyToManyCollection(): void
    {
        $orm = $this->createManyToManyOrm();
        $repository = $orm->getRepository(UserWithTagsFixture::class);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithTagsFixture::class, $user);

        $user->name = 'Johnny';
        $repository->persist($user);

        // The tags collection was never accessed, so persisting the user must not
        // load it or rewrite the join table.
        self::assertFalse($user->tags->isInitialized());

        $orm->getIdentityMap()->clear();
        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithTagsFixture::class, $user);
        self::assertSame('Johnny', $user->name);
        self::assertCount(2, $user->tags);
    }

    public function testPersistSyncsInitializedManyToManyCollection(): void
    {
        $orm = $this->createManyToManyOrm();
        $userRepository = $orm->getRepository(UserWithTagsFixture::class);
        $tagRepository = $orm->getRepository(TagFixture::class);

        $user = $userRepository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithTagsFixture::class, $user);
        $tag = $tagRepository->findOne(['id' => 3]);
        self::assertInstanceOf(TagFixture::class, $tag);

        $user->tags[] = $tag;
        $userRepository->persist($user);

        $orm->getIdentityMap()->clear();
        $user = $userRepository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithTagsFixture::class, $user);
        self::assertCount(3, $user->tags);
    }

    public function testPersistSkipsUninitializedOneToOneInverseProxy(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_one_to_one.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_one_to_one.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(ProfileFixture::class);

        $profile = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(ProfileFixture::class, $profile);

        $profile->bio = 'Updated bio';
        $repository->persist($profile);

        // The nullable inverse side is loaded with the profile; cascading to the unchanged user
        // writes nothing for it.
        $user = $profile->user;
        self::assertNotNull($user);
        self::assertSame('John', $user->name);

        $orm->getIdentityMap()->clear();
        $profile = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(ProfileFixture::class, $profile);
        self::assertSame('Updated bio', $profile->bio);
    }

    public function testWhereOnTwoRelationsToSameTable(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users_with_address.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $database->getPdo()->exec('UPDATE `users` SET `second_address_id` = 2 WHERE `id` = 1');

        $repository = $orm->getRepository(UserWithAddressFixture::class);

        $user = $repository->findOne(['address.city' => 'Springfield', 'secondAddress.city' => 'Shelbyville']);
        self::assertInstanceOf(UserWithAddressFixture::class, $user);
        self::assertSame(1, $user->id);

        $noUser = $repository->findOne(['address.city' => 'Shelbyville', 'secondAddress.city' => 'Springfield']);
        self::assertNull($noUser);

        $users = $repository->findAll(['address.country' => 'USA']);
        self::assertCount(2, $users);

        // A ManyToOne property name resolves to its foreign key column.
        $usersByAddress = $repository->findAll(['address' => 1]);
        self::assertCount(1, $usersByAddress);
        self::assertSame(1, $usersByAddress[0]->id);
    }

    public function testWhereOnSelfReferencingRelation(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_categories.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(CategoryFixture::class);

        $children = $repository->findAll(['parent.name' => 'Root']);
        self::assertCount(2, $children);
        self::assertSame(['Books', 'Music'], array_map(static fn(CategoryFixture $c): string => $c->name, $children));

        $grandchild = $repository->findOne(['parent.parent.name' => 'Root']);
        self::assertInstanceOf(CategoryFixture::class, $grandchild);
        self::assertSame('Novels', $grandchild->name);
        self::assertNotNull($grandchild->parent);
        self::assertSame('Books', $grandchild->parent->name);
    }

    public function testScalarForeignKeyColumnHoldsRawKey(): void
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users_with_address.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database.sql file');
        }

        $schema = new SchemaBuilder()
            ->addEntityPath(__DIR__ . '/Fixtures/Entity')
            ->build();

        $orm = new ORM($database, $schema);

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        $repository = $orm->getRepository(UserWithAddressIdFixture::class);

        $user = $repository->findOne(['id' => 1]);
        self::assertInstanceOf(UserWithAddressIdFixture::class, $user);
        self::assertSame(1, $user->addressId);
        self::assertNull($user->secondAddressId);

        $user->secondAddressId = 2;
        $repository->persist($user);

        $newUser = new UserWithAddressIdFixture(
            createdAt: new DateTimeImmutable('2024-01-01 00:00:00'),
            firstName: 'Jim',
            middleName: null,
            lastName: 'Doe',
            email: 'jim.doe@example.com',
            isActive: true,
            type: UserTypeEnum::User,
            addressId: 2,
            secondAddressId: 1,
        );
        $repository->persist($newUser);

        $statement = $database->getPdo()->query('SELECT `id`, `address_id`, `second_address_id` FROM `users` ORDER BY `id`');
        self::assertInstanceOf(PDOStatement::class, $statement);
        self::assertEquals([[1, 1, 2], [2, 2, null], [3, 2, 1]], $statement->fetchAll(PDO::FETCH_NUM));

        $this->expectException(\InvalidArgumentException::class);
        $repository->select()->with('addressId')->fetchAll();
    }

    private function createUsersOrm(): ORM
    {
        $database = new SqliteDatabase(':memory:');
        $sqlFileContent = file_get_contents(__DIR__ . '/Fixtures/Database/database_users.sql');
        if ($sqlFileContent === false) {
            throw new \RuntimeException('Cannot read database_users.sql file');
        }

        foreach (explode(';', $sqlFileContent) as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }

            $database->getPdo()->exec($sql);
        }

        return new ORM($database, new SchemaBuilder()->addEntityPath(__DIR__ . '/Fixtures/Entity')->build());
    }

    public function testSubqueries(): void
    {
        $orm = $this->createUsersOrm();
        $repository = $orm->getRepository(UserFixture::class);
        $ids = static fn(array $users): array => array_map(
            static fn(UserFixture $user): int => $user->id,
            array_filter($users, static fn(mixed $user): bool => $user instanceof UserFixture),
        );

        $janes = $orm->getQueryProvider()->select(UserFixture::class)->columns(['id'])->where(['firstName' => 'Jane']);
        self::assertSame([2], $ids($repository->select()->where(['lastName' => 'Doe'])->where(['id', 'IN', $janes])->fetchAll()));
        self::assertSame([1], $ids($repository->select()->where(['id', 'NOT IN', $janes])->fetchAll()));

        $maxId = $orm->getQueryProvider()->select(UserFixture::class)
            ->columns([new RawExpression('MAX(id)')])
            ->where(['lastName' => 'Doe']);
        self::assertSame([2], $ids($repository->select()->where(['id', '=', $maxId])->fetchAll()));
        self::assertSame([1], $ids($repository->select()->where(['id', '<', $maxId])->fetchAll()));
    }

    public function testConstraintViolationThrowsConstrainException(): void
    {
        $database = $this->createUsersOrm()->getQueryProvider()->getDatabase();
        $sql = 'INSERT INTO users (id, created_at, first_name, last_name, email, is_active, type) VALUES (1, 0, ?, ?, ?, 1, ?)';

        $this->expectException(ConstrainException::class);
        $database->execute($sql, ['Dup', 'Dup', 'dup@example.com', 'user']);
    }
}
