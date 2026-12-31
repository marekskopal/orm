<?php

declare(strict_types=1);

namespace MarekSkopal\ORM\Tests\Transaction;

use MarekSkopal\ORM\Database\DatabaseInterface;
use MarekSkopal\ORM\Entity\IdentityMap;
use MarekSkopal\ORM\Transaction\TransactionProvider;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TransactionProvider::class)]
#[UsesClass(IdentityMap::class)]
final class TransactionProviderTest extends TestCase
{
    public function testFailedCommitThatEndedTheTransactionRunsTheUndoLog(): void
    {
        // PostgreSQL rolls back by itself when a deferred constraint fails on commit.
        $active = false;
        $pdo = $this::createStub(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active = true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$active): bool {
            $active = false;

            throw new PDOException('Deferred constraint');
        });
        $database = $this::createStub(DatabaseInterface::class);
        $database->method('getPdo')->willReturn($pdo);

        $identityMap = new IdentityMap();
        $undone = [];

        try {
            new TransactionProvider($database, $identityMap)->transaction(static function () use ($identityMap, &$undone): void {
                foreach (['first', 'second'] as $effect) {
                    $identityMap->recordUndo([
                        static function () use (&$undone, $effect): void {
                            $undone[] = $effect;
                        }]);
                }
            });
            self::fail('The commit did not fail');
        } catch (PDOException $e) {
            self::assertSame('Deferred constraint', $e->getMessage());
        }

        self::assertSame(['second', 'first'], $undone);
    }

    public function testWorksWithoutAnIdentityMap(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $database = $this::createStub(DatabaseInterface::class);
        $database->method('getPdo')->willReturn($pdo);
        $transactionProvider = new TransactionProvider($database);

        self::assertTrue($transactionProvider->transaction($transactionProvider->inTransaction(...)));
        self::assertFalse($transactionProvider->inTransaction());

        $transactionProvider->beginTransaction();
        $transactionProvider->rollback();
        self::assertFalse($transactionProvider->inTransaction());
    }
}
