<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Doctrine\DBAL;

use Closure;
use Doctrine\DBAL\Connection;
use PDO;
use Throwable;

/**
 * @internal
 *
 * Runs a write operation in a transaction, so every statement of the operation is committed, or none.
 * When a transaction is already active on the connection, or when the connection is not in auto-commit mode,
 * the operation joins the transaction of the caller, without savepoint:
 * committing or rolling back stays the responsibility of the caller.
 */
final readonly class ConnectionTransaction
{
    /**
     * Run the operation in a transaction, unless disabled or already in a transaction of the caller.
     * When the operation fails, the transaction is rolled back and the original exception is rethrown.
     *
     * @param Closure(): void $operation
     */
    public static function run(Connection $connection, bool $enabled, Closure $operation): void
    {
        if (!$enabled || $connection->isTransactionActive() || !$connection->isAutoCommit()) {
            $operation();

            return;
        }

        // Connection::transactional() is not used on purpose: when the database already ended the transaction
        // on its own (a deadlock for instance), its rollback fails and replaces the original exception.
        $connection->beginTransaction();

        try {
            $operation();
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->isTransactionActive()) {
                try {
                    $connection->rollBack();
                } catch (Throwable) {
                    // the database already rolled back the transaction: the original exception matters
                    self::forgetEndedTransaction($connection);
                }
            }

            throw $exception;
        }
    }

    /**
     * Before PHP 8.4, PDO SQLite does not see that the database ended the transaction on its own:
     * PDO still believes a transaction is active, and refuses to begin the next one.
     * Starting a transaction in the database lets PDO roll it back, and forget about the ended one.
     * Errors are silenced: when the connection is unusable, the original exception matters.
     */
    private static function forgetEndedTransaction(Connection $connection): void
    {
        $native = $connection->getNativeConnection();
        if ($native instanceof PDO) {
            $errorMode = $native->getAttribute(PDO::ATTR_ERRMODE);
            $native->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
            $native->exec('BEGIN') !== false && $native->rollBack();
            $native->setAttribute(PDO::ATTR_ERRMODE, $errorMode);
        }
    }
}
