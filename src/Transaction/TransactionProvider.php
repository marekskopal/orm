<?php

declare(strict_types=1);

namespace MarekSkopal\ORM\Transaction;

use Closure;
use MarekSkopal\ORM\Database\DatabaseInterface;
use MarekSkopal\ORM\Entity\IdentityMap;
use MarekSkopal\ORM\Exception\TransactionException;

/**
 * Runs transactions and keeps the managed entities in step with them: a rollback also undoes the
 * in-memory effects of the flushes in the transaction (assigned ids, identity map registrations and
 * the snapshots used to detect changes). The property values of the entities are not changed back.
 */
readonly class TransactionProvider
{
    public function __construct(private DatabaseInterface $database, private ?IdentityMap $identityMap = null)
    {
    }

    public function beginTransaction(): void
    {
        $this->database->getPdo()->beginTransaction();
        $this->identityMap?->startUndoLog();
    }

    public function commit(): void
    {
        $pdo = $this->database->getPdo();
        $wasActive = $pdo->inTransaction();

        try {
            $pdo->commit();
        } catch (\Throwable $e) {
            // A failed commit may have rolled back already, e.g. on a deferred constraint in PostgreSQL.
            if ($wasActive && !$pdo->inTransaction()) {
                $this->identityMap?->runUndoLog();
            }

            throw $e;
        }

        $this->identityMap?->discardUndoLog();
    }

    public function rollback(): void
    {
        $this->database->getPdo()->rollBack();
        $this->identityMap?->runUndoLog();
    }

    public function inTransaction(): bool
    {
        return $this->database->getPdo()->inTransaction();
    }

    /**
     * Executes the given callback within a database transaction.
     * Commits on success, rolls back and re-throws on any exception.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed
    {
        if ($this->inTransaction()) {
            throw new TransactionException('A transaction is already active.');
        }

        $this->beginTransaction();

        try {
            $result = $callback();
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            // Without an active transaction there is nothing to roll back: the commit failed and ended
            // it, or a statement such as DDL on MySQL committed it implicitly.
            if ($this->inTransaction()) {
                $this->rollback();
            } else {
                $this->identityMap?->discardUndoLog();
            }

            throw $e;
        }
    }
}
