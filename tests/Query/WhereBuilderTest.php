<?php

declare(strict_types=1);

namespace MarekSkopal\ORM\Tests\Query;

use Closure;
use InvalidArgumentException;
use MarekSkopal\ORM\Database\DatabaseInterface;
use MarekSkopal\ORM\Query\Expression\RawExpression;
use MarekSkopal\ORM\Query\Model\Join;
use MarekSkopal\ORM\Query\Select;
use MarekSkopal\ORM\Query\Where\WhereBuilder;
use MarekSkopal\ORM\Relation\RelationResolver;
use MarekSkopal\ORM\Schema\ColumnSchema;
use MarekSkopal\ORM\Schema\EntitySchema;
use MarekSkopal\ORM\Schema\Provider\SchemaProvider;
use MarekSkopal\ORM\Tests\Fixtures\Entity\AddressFixture;
use MarekSkopal\ORM\Tests\Fixtures\Entity\Enum\UserTypeEnum;
use MarekSkopal\ORM\Tests\Fixtures\Entity\UserFixture;
use MarekSkopal\ORM\Tests\Fixtures\Schema\AddressEntitySchemaFixture;
use MarekSkopal\ORM\Tests\Fixtures\Schema\UserEntityWithAddressSchemaFixture;
use MarekSkopal\ORM\Utils\NameUtils;
use MarekSkopal\ORM\Utils\QuoteUtils;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WhereBuilder::class)]
#[UsesClass(Select::class)]
#[UsesClass(ColumnSchema::class)]
#[UsesClass(EntitySchema::class)]
#[UsesClass(Join::class)]
#[UsesClass(NameUtils::class)]
#[UsesClass(QuoteUtils::class)]
#[UsesClass(RawExpression::class)]
final class WhereBuilderTest extends TestCase
{
    /** @var Select<UserFixture> */
    private Select $select;

    private WhereBuilder $whereBuilder;

    private static int $calls = 0;

    protected function setUp(): void
    {
        $database = $this::createStub(DatabaseInterface::class);
        $database->method('getPdo')->willReturn($this::createStub(PDO::class));
        $database->method('getIdentifierQuoteChar')->willReturn('`');
        $relationResolver = $this::createStub(RelationResolver::class);
        $schemaProvider = $this::createStub(SchemaProvider::class);
        $schemaProvider->method('getEntitySchema')
            ->willReturnMap([
                [UserFixture::class, UserEntityWithAddressSchemaFixture::create()],
                [AddressFixture::class, AddressEntitySchemaFixture::create()],
            ]);

        $this->select = new Select(
            $database,
            UserFixture::class,
            UserEntityWithAddressSchemaFixture::create(),
            $relationResolver,
            $schemaProvider,
        );

        $this->whereBuilder = new WhereBuilder($this->select);
    }

    public function testBuild(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id' => 1,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ]);

        self::assertSame(
            '`u`.`id`=? AND `u`.`first_name`=? AND `u`.`last_name`=?',
            $whereBuilder->build(),
        );
    }

    public function testGetParams(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id' => 1,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ]);

        self::assertSame(
            [1, 'John', 'Doe'],
            $whereBuilder->getParams(),
        );
    }

    /** @param array<mixed> $value */
    #[TestWith([['id', '>', 0]])]
    #[TestWith([['id', '!=', null]])]
    #[TestWith([['John', 'Jane']])]
    #[TestWith([['operator' => '!=']])]
    #[TestWith([[]])]
    public function testArrayValueForColumnNameIsRejected(array $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Condition for column "first_name" must not be an array');
        // @phpstan-ignore argument.type
        $this->whereBuilder->where(['id' => 1, 'first_name' => $value]);
    }

    public function testArrayValueForColumnNameIsRejectedInOrWhere(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->whereBuilder->orWhere(['first_name' => ['id', '>', 0]]);
    }

    public function testListOfTriplesIsAccepted(): void
    {
        $this->whereBuilder->where([['id', '>', 0], ['first_name', 'IN', ['John', 'Jane']]]);

        self::assertSame('`u`.`id`>? AND `u`.`first_name` IN (?,?)', $this->whereBuilder->build());
        self::assertSame([0, 'John', 'Jane'], $this->whereBuilder->getParams());
    }

    public function testBuildOr(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id' => 1,
        ]);
        $whereBuilder->orWhere([
            'first_name' => 'John',
            'last_name' => 'Doe',
        ]);

        self::assertSame(
            '`u`.`id`=? OR `u`.`first_name`=? AND `u`.`last_name`=?',
            $whereBuilder->build(),
        );
    }

    /** @param Closure(WhereBuilder): mixed $nested */
    #[DataProvider('emptyNestedConditionProvider')]
    public function testEmptyNestedConditionIsIgnored(Closure $nested): void
    {
        $this->whereBuilder->where($nested);
        self::assertSame('', $this->whereBuilder->build());

        $this->whereBuilder->where(['id' => 1])->where($nested)->orWhere($nested);
        self::assertSame('`u`.`id`=?', $this->whereBuilder->build());
        self::assertSame([1], $this->whereBuilder->getParams());
    }

    /** @return iterable<string, array{Closure(WhereBuilder): mixed}> */
    public static function emptyNestedConditionProvider(): iterable
    {
        yield 'no condition' => [static fn(WhereBuilder $where): null => null];
        yield 'empty where' => [static fn(WhereBuilder $where): WhereBuilder => $where->where([])];
        yield 'empty orWhere' => [static fn(WhereBuilder $where): WhereBuilder => $where->orWhere([])];
        yield 'empty nested where' => [
            static fn(WhereBuilder $where): WhereBuilder => $where->where(static fn(WhereBuilder $inner): null => null),
        ];
    }

    public function testBuildOrOr(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id' => 1,
        ]);
        $whereBuilder->orWhere(
            ['first_name' => 'John'],
        );
        $whereBuilder->orWhere(
            ['last_name' => 'Doe'],
        );

        self::assertSame(
            '`u`.`id`=? OR `u`.`first_name`=? OR `u`.`last_name`=?',
            $whereBuilder->build(),
        );
    }

    public function testBuildOrWithoutWhere(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->orWhere(['first_name' => 'John']);
        $whereBuilder->orWhere(['last_name' => 'Doe']);

        self::assertSame(
            '`u`.`first_name`=? OR `u`.`last_name`=?',
            $whereBuilder->build(),
        );
    }

    public function testBuildSubOrWithoutWhere(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where(fn(WhereBuilder $builder) => $builder->orWhere(['first_name' => 'John']));

        self::assertSame(
            '(`u`.`first_name`=?)',
            $whereBuilder->build(),
        );
    }

    public function testBuildEmptyOrWhereIsIgnored(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where(['id' => 1]);
        $whereBuilder->orWhere([]);

        self::assertSame(
            '`u`.`id`=?',
            $whereBuilder->build(),
        );
    }

    public function testWhereAfterOrWhereAppliesToAllConditions(): void
    {
        $this->whereBuilder->where(['id' => 1])->orWhere(['first_name' => 'John'])->where(['last_name' => 'Doe']);

        self::assertSame('(`u`.`id`=? OR `u`.`first_name`=?) AND `u`.`last_name`=?', $this->whereBuilder->build());
        self::assertSame([1, 'John', 'Doe'], $this->whereBuilder->getParams());
    }

    public function testWhereAfterOnlyOrWhere(): void
    {
        $this->whereBuilder->orWhere(['id' => 1])->orWhere(['id' => 2])->where(['last_name' => 'Doe']);

        self::assertSame('(`u`.`id`=? OR `u`.`id`=?) AND `u`.`last_name`=?', $this->whereBuilder->build());
        self::assertSame([1, 2, 'Doe'], $this->whereBuilder->getParams());
    }

    public function testRepeatedWhereAndOrWhereApplyLeftToRight(): void
    {
        $this->whereBuilder
            ->where(['id' => 1])
            ->orWhere(['id' => 2])
            ->where(['last_name' => 'Doe'])
            ->where(['first_name' => 'John'])
            ->orWhere(['id' => 3])
            ->where(['id', 'IN', [4, 5]]);

        self::assertSame(
            '((`u`.`id`=? OR `u`.`id`=?) AND `u`.`last_name`=? AND `u`.`first_name`=? OR `u`.`id`=?) AND `u`.`id` IN (?,?)',
            $this->whereBuilder->build(),
        );
        self::assertSame([1, 2, 'Doe', 'John', 3, 4, 5], $this->whereBuilder->getParams());
    }

    public function testWhereAfterOrWhereInNestedCondition(): void
    {
        $this->whereBuilder
            ->where(['id' => 1])
            ->where(static function (WhereBuilder $where): void {
                $where->where(['id' => 2])->orWhere(['id' => 3])->where(['last_name' => 'Doe']);
            });

        self::assertSame('`u`.`id`=? AND ((`u`.`id`=? OR `u`.`id`=?) AND `u`.`last_name`=?)', $this->whereBuilder->build());
        self::assertSame([1, 2, 3, 'Doe'], $this->whereBuilder->getParams());
    }

    public function testNestedWhereAfterOrWhere(): void
    {
        $this->whereBuilder
            ->where(['id' => 1])
            ->orWhere(['id' => 2])
            ->where(static fn(WhereBuilder $where): WhereBuilder => $where->where(['id' => 3])->orWhere(['id' => 4]));

        self::assertSame('(`u`.`id`=? OR `u`.`id`=?) AND (`u`.`id`=? OR `u`.`id`=?)', $this->whereBuilder->build());
        self::assertSame([1, 2, 3, 4], $this->whereBuilder->getParams());
    }

    public function testEmptyWhereAfterOrWhereChangesNothing(): void
    {
        $this->whereBuilder->where(['id' => 1])->orWhere(['id' => 2])->where([])->orWhere(['id' => 3]);

        self::assertSame('`u`.`id`=? OR `u`.`id`=? OR `u`.`id`=?', $this->whereBuilder->build());
    }

    public function testWhereAfterEmptyOrWhere(): void
    {
        $this->whereBuilder->orWhere([])->where(['id' => 1]);

        self::assertSame('`u`.`id`=?', $this->whereBuilder->build());
    }

    public function testBuildSub(): void
    {
        // id=1 AND ((first_name='John' AND last_name='Doe') OR (first_name='Jane' AND last_name='Doe'))

        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id' => 1,
        ]);
        $whereBuilder->where(fn(WhereBuilder $builder) => $builder
            ->where([
                'first_name' => 'John',
                'last_name' => 'Doe',
            ])
            ->orWhere([
                'first_name' => 'Jane',
                'last_name' => 'Doe',
            ]),);

        self::assertSame(
            '`u`.`id`=? AND (`u`.`first_name`=? AND `u`.`last_name`=? OR `u`.`first_name`=? AND `u`.`last_name`=?)',
            $whereBuilder->build(),
        );
    }

    public function testGetParamsSub(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id' => 1,
        ]);
        $whereBuilder->where(fn(WhereBuilder $builder) => $builder
            ->where([
                'first_name' => 'John',
                'last_name' => 'Doe',
            ])
            ->orWhere([
                'first_name' => 'Jane',
                'last_name' => 'Doe',
            ]),);

        self::assertSame(
            [1, 'John', 'Doe', 'Jane', 'Doe'],
            $whereBuilder->getParams(),
        );
    }

    public function testBuildIsNull(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where(['middle_name' => null]);

        self::assertSame('`u`.`middle_name` IS NULL', $whereBuilder->build());
        self::assertSame([], $whereBuilder->getParams());
    }

    #[TestWith(['!='])]
    #[TestWith(['<>'])]
    public function testBuildIsNotNull(string $operator): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where(['middle_name', $operator, null]);

        self::assertSame('`u`.`middle_name` IS NOT NULL', $whereBuilder->build());
        self::assertSame([], $whereBuilder->getParams());
    }

    public function testBuildNullSkipsParamButKeepsOrder(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id' => 1,
            'middle_name' => null,
            'first_name' => 'John',
        ]);

        self::assertSame('`u`.`id`=? AND `u`.`middle_name` IS NULL AND `u`.`first_name`=?', $whereBuilder->build());
        self::assertSame([1, 'John'], $whereBuilder->getParams());
    }

    public function testBuildNullWithUnsupportedOperatorThrowsException(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where(['id', '<', null]);

        $this->expectException(InvalidArgumentException::class);
        $whereBuilder->build();
    }

    /** @param list<int> $expectedParams */
    #[TestWith([true, [1]])]
    #[TestWith([false, [0]])]
    public function testGetParamsBool(bool $value, array $expectedParams): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where(['is_active' => $value]);

        self::assertSame('`u`.`is_active`=?', $whereBuilder->build());
        self::assertSame($expectedParams, $whereBuilder->getParams());
    }

    public function testGetParamsBoolInArray(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where(['is_active', 'IN', [true, false]]);

        self::assertSame([1, 0], $whereBuilder->getParams());
    }

    public function testBuildIn(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id',
            'IN',
            [1, 2, 3],
        ]);

        self::assertSame(
            '`u`.`id` IN (?,?,?)',
            $whereBuilder->build(),
        );
    }

    #[TestWith(['IN', '1=0'])]
    #[TestWith(['NOT IN', '1=1'])]
    #[TestWith(['not in', '1=1'])]
    public function testBuildInEmptyArray(string $operator, string $expectedSql): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where(['id', $operator, []]);

        self::assertSame($expectedSql, $whereBuilder->build());
        self::assertSame([], $whereBuilder->getParams());
    }

    public function testBuildInEmptyArrayKeepsOtherConditionsAndParams(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            ['first_name', '=', 'John'],
            ['id', 'IN', []],
            ['last_name', '=', 'Doe'],
        ]);

        self::assertSame('`u`.`first_name`=? AND 1=0 AND `u`.`last_name`=?', $whereBuilder->build());
        self::assertSame(['John', 'Doe'], $whereBuilder->getParams());
    }

    public function testGetParamsIn(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id',
            'IN',
            [1, 2, 3],
        ]);

        self::assertSame(
            [1, 2, 3],
            $whereBuilder->getParams(),
        );
    }

    public function testBuildInSelect(): void
    {
        $whereBuilder = $this->whereBuilder;

        $select = $this->select;
        $select->columns(['id'])
            ->where([
                'first_name' => 'John',
            ]);

        $whereBuilder->where([
            'id',
            'IN',
            $select,
        ]);

        self::assertSame(
            '`u`.`id` IN (' . $select->getSql() . ')',
            $whereBuilder->build(),
        );
    }

    public function testInSelectBindsSubqueryParams(): void
    {
        $select = $this->select;
        $select->columns(['id'])->where(['first_name' => 'John'])->where(['last_name', '!=', 'Doe']);

        $this->whereBuilder->where(['is_active' => true])->where(['id', 'IN', $select])->where(['email' => 'a@b.c']);

        // The subquery's params bind in place, between the outer ones.
        self::assertSame([1, 'John', 'Doe', 'a@b.c'], $this->whereBuilder->getParams());
    }

    #[TestWith(['=', '`u`.`id` = ('])]
    #[TestWith(['>', '`u`.`id` > ('])]
    public function testComparisonWithSelect(string $operator, string $expectedPrefix): void
    {
        $select = $this->select;
        $select->columns(['id'])->where(['first_name' => 'John']);

        $this->whereBuilder->where(['id', $operator, $select]);

        self::assertSame($expectedPrefix . $select->getSql() . ')', $this->whereBuilder->build());
        self::assertSame(['John'], $this->whereBuilder->getParams());
    }

    public function testInRejectsScalarValue(): void
    {
        $this->whereBuilder->where(['id', 'IN', 1]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('IN condition must have array or Select as value');
        $this->whereBuilder->build();
    }

    #[TestWith(['='])]
    #[TestWith(['!='])]
    #[TestWith(['>'])]
    #[TestWith(['LIKE'])]
    #[TestWith(['not like'])]
    public function testScalarOperatorRejectsArrayValue(string $operator): void
    {
        $this->whereBuilder->where(['first_name', $operator, ['John']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be used with an array value');
        $this->whereBuilder->build();
    }

    public function testArrayValuesCannotShiftParametersOfOtherConditions(): void
    {
        // Three placeholders and three values in total, but the second value would bind to "id".
        $this->whereBuilder->where([
            ['first_name', '=', ['John', 1]],
            ['id', '=', 2],
            ['last_name', '!=', []],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->whereBuilder->build();
    }

    #[TestWith(['IN'])]
    #[TestWith(['NOT IN'])]
    public function testInRejectsNestedArray(string $operator): void
    {
        $this->whereBuilder->where(['id', $operator, [1, [2, 3]]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Values of an IN condition must not be arrays or Select objects');
        $this->whereBuilder->build();
    }

    public function testInRejectsSelectAsElement(): void
    {
        $this->whereBuilder->where(['id', 'IN', [$this->select]]);

        $this->expectException(InvalidArgumentException::class);
        $this->whereBuilder->build();
    }

    public function testGetParamsBackedEnum(): void
    {
        $this->whereBuilder->where(['type' => UserTypeEnum::Admin])->where(['type', 'IN', [UserTypeEnum::User]]);

        self::assertSame(['admin', 'user'], $this->whereBuilder->getParams());
    }

    public function testBuildRelation(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'address.id' => 1,
        ]);

        self::assertSame(
            '`a`.`id`=?',
            $whereBuilder->build(),
        );
    }

    public function testBuildLike(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'first_name',
            'LIKE',
            '%John%',
        ]);

        self::assertSame(
            '`u`.`first_name` LIKE ?',
            $whereBuilder->build(),
        );
    }

    public function testBuildNotLike(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'first_name',
            'not like',
            '%John%',
        ]);

        self::assertSame(
            '`u`.`first_name` NOT LIKE ?',
            $whereBuilder->build(),
        );
    }

    public function testBuildNotIn(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id',
            'NOT IN',
            [1, 2, 3],
        ]);

        self::assertSame(
            '`u`.`id` NOT IN (?,?,?)',
            $whereBuilder->build(),
        );
    }

    #[TestWith(['='])]
    #[TestWith(['!='])]
    #[TestWith(['<>'])]
    #[TestWith(['<'])]
    #[TestWith(['<='])]
    #[TestWith(['>'])]
    #[TestWith(['>='])]
    public function testBuildAllowedOperator(string $operator): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id',
            $operator,
            1,
        ]);

        self::assertSame(
            '`u`.`id`' . $operator . '?',
            $whereBuilder->build(),
        );
    }

    public function testBuildRawExpressionColumn(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            new RawExpression('lower(`u`.`email`)'),
            '=',
            'john@example.com',
        ]);

        self::assertSame(
            'lower(`u`.`email`)=?',
            $whereBuilder->build(),
        );
    }

    public function testWhereAcceptsInvokableObject(): void
    {
        $nested = new class {
            public function __invoke(WhereBuilder $where): void
            {
                $where->where(['id' => 1])->orWhere(['id' => 2]);
            }
        };

        $this->whereBuilder->where($nested);

        self::assertSame('(`u`.`id`=? OR `u`.`id`=?)', $this->whereBuilder->build());
    }

    public function testWhereAcceptsFirstClassCallable(): void
    {
        $this->whereBuilder->where(self::addCondition(...));

        self::assertSame('(`u`.`id`=?)', $this->whereBuilder->build());
    }

    /** @param array{class-string, string}|callable-string $params */
    #[TestWith([[self::class, 'addCondition']])]
    #[TestWith([self::class . '::addCondition'])]
    public function testWhereDoesNotCallArraysAndStrings(array|string $params): void
    {
        self::$calls = 0;

        foreach (['where', 'orWhere'] as $method) {
            try {
                // @phpstan-ignore-next-line argument.type
                $this->whereBuilder->{$method}($params);
                self::fail('The callable was accepted');
            } catch (InvalidArgumentException) {
                self::assertSame(0, self::$calls);
            }
        }
    }

    public static function addCondition(WhereBuilder $where): void
    {
        self::$calls++;
        $where->where(['id' => 1]);
    }

    public function testBuildInvalidColumnThrowsException(): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id` = 1 OR (SELECT 1) -- ',
            '=',
            1,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $whereBuilder->build();
    }

    #[TestWith(['= 1 OR 1=1 -- '])]
    #[TestWith(['= (SELECT password FROM users LIMIT 1) OR id ='])]
    #[TestWith(['BETWEEN'])]
    #[TestWith([''])]
    public function testBuildNotAllowedOperatorThrowsException(string $operator): void
    {
        $whereBuilder = $this->whereBuilder;

        $whereBuilder->where([
            'id',
            $operator,
            1,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $whereBuilder->build();
    }
}
