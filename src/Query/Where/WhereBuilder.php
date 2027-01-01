<?php

declare(strict_types=1);

namespace MarekSkopal\ORM\Query\Where;

use BackedEnum;
use DateTimeInterface;
use MarekSkopal\ORM\Query\Expression\RawExpression;
use MarekSkopal\ORM\Query\Select;
use Ramsey\Uuid\UuidInterface;

/**
 * @phpstan-type WhereValues scalar|DateTimeInterface|UuidInterface|BackedEnum|Select<covariant object>|array<scalar|DateTimeInterface|UuidInterface|BackedEnum>|null
 * @phpstan-type WhereListValue scalar|DateTimeInterface|UuidInterface|BackedEnum|Select<covariant object>|null
 * @phpstan-type WhereList array<string,WhereListValue>
 * @phpstan-type WhereParams array{0: string|RawExpression, 1: string, 2: WhereValues}
 * @phpstan-type WhereListParams list<WhereParams>
 * @phpstan-type WhereBuilderCallable callable(WhereBuilder $builder): mixed
 * @phpstan-type Where WhereList|WhereParams|WhereListParams|WhereBuilderCallable
 */
class WhereBuilder
{
    private const array AllowedOperators = ['=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN'];

    /** @var list<WhereParams|WhereBuilder> */
    private array $where = [];

    /** @var list<WhereBuilder> */
    private array $orWhere = [];

    /** @param Select<covariant object> $select */
    public function __construct(private readonly Select $select,)
    {
    }

    /**
     * Copies the conditions into a builder bound to another Select. Nested builders are
     * copied too, so relation paths in them register joins on the new Select.
     *
     * @param Select<covariant object> $select
     */
    public function copyFor(Select $select): self
    {
        $copy = new self($select);
        $copy->where = array_map(
            static fn(array|WhereBuilder $where): array|WhereBuilder => $where instanceof WhereBuilder ? $where->copyFor($select) : $where,
            $this->where,
        );
        $copy->orWhere = array_map(static fn(WhereBuilder $orWhere): WhereBuilder => $orWhere->copyFor($select), $this->orWhere);

        return $copy;
    }

    /**
     * Adds a condition that applies to everything added before it, including orWhere() groups.
     *
     * @param Where $params
     */
    public function where(array|callable $params): self
    {
        if ($params === []) {
            return $this;
        }

        // AND binds tighter than OR: without the parentheses the new condition would restrict
        // only the first OR branch.
        if ($this->orWhere !== []) {
            $group = new WhereBuilder($this->select);
            $group->where = $this->where;
            $group->orWhere = $this->orWhere;
            $this->where = [$group];
            $this->orWhere = [];
        }

        // Only objects are called. A string or an array such as ['Class', 'method'] may come from a
        // request, and calling it would run code the application never passed.
        if (!is_array($params)) {
            if (is_string($params)) {
                throw new \InvalidArgumentException('A nested condition must be a closure or an invokable object.');
            }

            /** @phpstan-var WhereBuilderCallable $params */
            $builder = new WhereBuilder($this->select);
            // The callable configures the builder in place; its return value is irrelevant,
            // so closures that do not return anything work too.
            $params($builder);
            if (!$builder->isEmpty()) {
                $this->where[] = $builder;
            }
            return $this;
        }

        if (
            count($params) === 3
            && (
                is_string($params[0] ?? null)
                || ($params[0] ?? null) instanceof RawExpression
            )
            && is_string($params[1] ?? null)
            && array_key_exists(2, $params)
        ) {
            /** @phpstan-var WhereParams $params */
            $this->where[] = $params;
            return $this;
        }

        /** @phpstan-var WhereList|WhereListParams $params */
        foreach ($params as $column => $param) {
            if (is_array($param)) {
                // An array under a column name must not be read as a [column, operator, value] triple:
                // it would replace the condition on the named column.
                if (is_string($column)) {
                    throw new \InvalidArgumentException(
                        sprintf('Condition for column "%s" must not be an array; use ["%s", "IN", $values].', $column, $column),
                    );
                }

                /** @phpstan-var WhereParams $param */
                $this->where[] = $param;
                continue;
            }

            if (!is_string($column)) {
                throw new \InvalidArgumentException(
                    'A condition must be a [column, operator, value] array or have a column name as its key.'
                    . ' Pass a method as a nested condition with $object->method(...).',
                );
            }

            $this->where[] = [$column, '=', $param];
        }

        return $this;
    }

    /** @param Where $params */
    public function orWhere(array|callable $params): self
    {
        $builder = new WhereBuilder($this->select)->where($params);
        if (!$builder->isEmpty()) {
            $this->orWhere[] = $builder;
        }

        return $this;
    }

    public function build(): string
    {
        $parts = [];
        if (count($this->where) > 0) {
            $parts[] = $this->buildWhere($this->where);
        }

        foreach ($this->orWhere as $builder) {
            $parts[] = $builder->build();
        }

        return implode(' OR ', $parts);
    }

    /** @return list<string|int|float> */
    public function getParams(): array
    {
        $values = [];
        $this->collectParamsValues($this->where, $values);
        $this->collectParamsValues($this->orWhere, $values);
        return $values;
    }

    private function isEmpty(): bool
    {
        return $this->where === [] && $this->orWhere === [];
    }

    /** @param list<WhereParams|WhereBuilder> $where */
    private function buildWhere(array $where): string
    {
        $query = [];

        foreach ($where as $condition) {
            if ($condition instanceof WhereBuilder) {
                $query[] = '(' . $condition->build() . ')';
                continue;
            }

            $column = $this->select->parseColumn($condition[0]);
            $operator = $this->normalizeOperator($condition[1]);

            if ($condition[2] === null) {
                $query[] = $column . ' ' . match ($operator) {
                    '=' => 'IS NULL',
                    '!=', '<>' => 'IS NOT NULL',
                    default => throw new \InvalidArgumentException(
                        sprintf('Operator "%s" cannot be used with a null value; use "=" or "!=".', $operator),
                    ),
                };
                continue;
            }

            if ($operator === 'IN' || $operator === 'NOT IN') {
                if (is_array($condition[2])) {
                    // "IN ()" is a syntax error on MySQL and PostgreSQL. An empty list can
                    // never match, so IN is always false and NOT IN is always true.
                    if ($condition[2] === []) {
                        $query[] = $operator === 'IN' ? '1=0' : '1=1';
                        continue;
                    }

                    $this->checkInValues($condition[2]);

                    $query[] = $column . ' ' . $operator . ' (' . implode(
                        ',',
                        array_map(fn($value): string => '?', $condition[2]),
                    ) . ')';
                    continue;
                }

                if ($condition[2] instanceof Select) {
                    $query[] = $column . ' ' . $operator . ' (' . $condition[2]->getSql() . ')';
                    continue;
                }

                throw new \InvalidArgumentException('IN condition must have array or Select as value');
            }

            // A scalar subquery; its params bind in place of the placeholder.
            if ($condition[2] instanceof Select) {
                $query[] = $column . ' ' . $operator . ' (' . $condition[2]->getSql() . ')';
                continue;
            }

            // One placeholder takes exactly one value: the elements of an array would shift the
            // parameters of the conditions after it.
            if (is_array($condition[2])) {
                throw new \InvalidArgumentException(
                    sprintf('Operator "%s" cannot be used with an array value; use "IN" or "NOT IN".', $operator),
                );
            }

            if ($operator === 'LIKE' || $operator === 'NOT LIKE') {
                $query[] = $column . ' ' . $operator . ' ?';
                continue;
            }

            $query[] = $column . $operator . '?';
        }

        return implode(' AND ', $query);
    }

    /**
     * Each element binds to one placeholder, so nested arrays and subqueries, which bind any number
     * of parameters, are rejected.
     *
     * @param array<mixed> $values
     */
    private function checkInValues(array $values): void
    {
        foreach ($values as $value) {
            if (is_array($value) || $value instanceof Select) {
                throw new \InvalidArgumentException('Values of an IN condition must not be arrays or Select objects');
            }
        }
    }

    private function normalizeOperator(string $operator): string
    {
        $normalized = preg_replace('/\s+/', ' ', strtoupper(trim($operator)));

        if ($normalized === null || !in_array($normalized, self::AllowedOperators, true)) {
            throw new \InvalidArgumentException(sprintf('Operator "%s" is not allowed in where condition', $operator));
        }

        return $normalized;
    }

    /**
     * @param list<WhereParams|WhereBuilder> $params
     * @param list<string|int|float> $values
     * @param-out list<string|int|float> $values
     */
    private function collectParamsValues(array $params, array &$values): void
    {
        foreach ($params as $condition) {
            if ($condition instanceof WhereBuilder) {
                array_push($values, ...$condition->getParams());
                continue;
            }

            // Null is rendered as IS NULL / IS NOT NULL and binds no parameter.
            if ($condition[2] === null) {
                continue;
            }

            $conditionValue = $this->getScalarParamsValues($condition[2]);

            if (is_array($conditionValue)) {
                array_push($values, ...array_values($conditionValue));
                continue;
            }

            $values[] = $conditionValue;
        }
    }

    /**
     * @param scalar|DateTimeInterface|UuidInterface|BackedEnum|Select<covariant object>|array<scalar|DateTimeInterface|UuidInterface|BackedEnum> $conditionValue
     * @return string|int|float|array<string|int|float>
     */
    private function getScalarParamsValues(string|int|float|bool|object|array $conditionValue): string|int|float|array
    {
        if (is_array($conditionValue)) {
            return array_map(
                // @phpstan-ignore-next-line return.type
                fn (string|int|float|bool|object $conditionValueItem): string|int|float => $this->getScalarParamsValues(
                    $conditionValueItem,
                ),
                $conditionValue,
            );
        }

        // PDO binds false as an empty string, which never matches an integer column.
        if (is_bool($conditionValue)) {
            return (int) $conditionValue;
        }

        if ($conditionValue instanceof Select) {
            return $conditionValue->getWhereBuilder()->getParams();
        }

        if ($conditionValue instanceof DateTimeInterface) {
            return $conditionValue->format('Y-m-d H:i:s');
        }

        if ($conditionValue instanceof UuidInterface) {
            return $conditionValue->toString();
        }

        if ($conditionValue instanceof BackedEnum) {
            return $conditionValue->value;
        }

        return $conditionValue;
    }
}
