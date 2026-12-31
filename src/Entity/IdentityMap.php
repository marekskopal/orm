<?php

declare(strict_types=1);

namespace MarekSkopal\ORM\Entity;

use BackedEnum;
use Closure;
use Stringable;

/**
 * Tracks the one instance per entity class and primary key, and a snapshot of each managed
 * entity's column values as last read from or written to the database.
 *
 * Keys are normalised: integers stay integers, everything else (UUIDs, manual string keys) becomes
 * a string, so a key read from a row and the same key held by an entity property match.
 *
 * Snapshots are keyed by object id. That is safe because every entity with a snapshot is registered
 * here, which keeps it alive: an id cannot be reused while its snapshot exists. Snapshots go when the
 * entity is removed or the map is cleared. (A WeakMap would add cycle-collector work for every
 * hydrated entity, and its weak keys buy nothing while the map holds the entities strongly.)
 */
class IdentityMap
{
    /** @var array<class-string, array<int|string, object>> */
    private array $entities = [];

    /** @var array<int, list<mixed>|array<string, string|int|float|null>> object id => snapshot */
    private array $snapshots = [];

    /** @var list<Closure(): void> */
    private array $clearListeners = [];

    /** @var list<Closure(): void>|null undoes the in-memory effects of the open transaction; null outside of one */
    private ?array $undoLog = null;

    public static function key(mixed $id): int|string
    {
        return match (true) {
            is_int($id), is_string($id) => $id,
            $id instanceof BackedEnum => $id->value,
            $id instanceof Stringable, is_float($id) => (string) $id,
            default => throw new \InvalidArgumentException(
                sprintf('Cannot use a value of type "%s" as an entity key.', get_debug_type($id)),
            ),
        };
    }

    /**
     * @template T of object
     * @param class-string<T> $entityClass
     * @return T|null
     */
    public function get(string $entityClass, mixed $id): ?object
    {
        /** @var T|null $entity */
        $entity = $this->entities[$entityClass][self::key($id)] ?? null;
        return $entity;
    }

    public function add(object $entity, mixed $id): void
    {
        $key = self::key($id);
        $previous = $this->entities[$entity::class][$key] ?? null;
        if ($previous !== null && $previous !== $entity) {
            // Only registered entities may keep a snapshot: the replaced one is no longer kept alive here.
            unset($this->snapshots[spl_object_id($previous)]);
        }

        $this->entities[$entity::class][$key] = $entity;
    }

    /** Whether this exact instance is the one registered for its class and id. */
    public function contains(object $entity, mixed $id): bool
    {
        return ($this->entities[$entity::class][self::key($id)] ?? null) === $entity;
    }

    /** Forgets an entity: its registration (if it is the registered instance) and its snapshot. */
    public function remove(object $entity, mixed $id): void
    {
        $key = self::key($id);
        if (($this->entities[$entity::class][$key] ?? null) === $entity) {
            unset($this->entities[$entity::class][$key]);
        }

        unset($this->snapshots[spl_object_id($entity)]);
    }

    /** @return list<mixed>|array<string, string|int|float|null>|null */
    public function getSnapshot(object $entity): ?array
    {
        return $this->snapshots[spl_object_id($entity)] ?? null;
    }

    /** @param list<mixed>|array<string, string|int|float|null> $snapshot */
    public function setSnapshot(object $entity, array $snapshot): void
    {
        $this->snapshots[spl_object_id($entity)] = $snapshot;
    }

    public function removeSnapshot(object $entity): void
    {
        unset($this->snapshots[spl_object_id($entity)]);
    }

    public function hasSnapshot(object $entity): bool
    {
        return isset($this->snapshots[spl_object_id($entity)]);
    }

    /**
     * Returns the entity map by reference, so the relation resolver can read and write it on the
     * hydration hot path without a method call per row.
     *
     * @internal used by RelationResolver
     * @return array<class-string, array<int|string, object>>
     */
    public function &getEntitiesReference(): array
    {
        return $this->entities;
    }

    /**
     * Returns the snapshots by reference, so generated hydrators record one without a method call.
     *
     * @internal used by RelationResolver
     * @return array<int, list<mixed>|array<string, string|int|float|null>>
     */
    public function &getSnapshotsReference(): array
    {
        return $this->snapshots;
    }

    /** Moves a snapshot to another object, e.g. from the instance behind a proxy to the proxy. */
    public function moveSnapshot(object $from, object $to): void
    {
        $fromId = spl_object_id($from);
        if (!isset($this->snapshots[$fromId])) {
            return;
        }

        $this->snapshots[spl_object_id($to)] = $this->snapshots[$fromId];
        unset($this->snapshots[$fromId]);
    }

    /** Runs $listener whenever the map is cleared, so state tied to managed entities is dropped too. */
    public function onClear(Closure $listener): void
    {
        $this->clearListeners[] = $listener;
    }

    /**
     * Starts collecting what a rollback has to undo in memory.
     *
     * @internal used by TransactionProvider
     */
    public function startUndoLog(): void
    {
        $this->undoLog = [];
    }

    /**
     * Adds the effects of a flush to the open transaction; ignored when no undo log was started.
     *
     * @internal used by UnitOfWork
     * @param list<Closure(): void> $undo in the order the effects happened
     */
    public function recordUndo(array $undo): void
    {
        if ($this->undoLog !== null) {
            array_push($this->undoLog, ...$undo);
        }
    }

    /**
     * Ends the undo log without running it, e.g. after a commit.
     *
     * @internal used by TransactionProvider and UnitOfWork
     */
    public function discardUndoLog(): void
    {
        $this->undoLog = null;
    }

    /**
     * Undoes the recorded effects, latest first, and ends the undo log.
     *
     * @internal used by TransactionProvider
     */
    public function runUndoLog(): void
    {
        $undoLog = $this->undoLog ?? [];
        $this->undoLog = null;

        foreach (array_reverse($undoLog) as $undo) {
            $undo();
        }
    }

    public function clear(): void
    {
        $this->entities = [];
        $this->snapshots = [];

        // The entities are detached now: restoring their snapshots would leave snapshots of
        // unregistered objects, whose object ids can be reused.
        if ($this->undoLog !== null) {
            $this->undoLog = [];
        }

        foreach ($this->clearListeners as $listener) {
            $listener();
        }
    }
}
