<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Doctrine\DBAL;

use Closure;
use Doctrine\DBAL\Connection;

/**
 * @internal
 *
 * Runs a write operation in a transaction, so every statement of the operation is committed, or none.
 * When a transaction is already active on the connection, the operation joins it, without savepoint:
 * committing or rolling back stays the responsibility of whoever opened it.
 */
final readonly class ConnectionTransaction
{
    /**
     * Run the operation in a transaction, unless disabled or already in a transaction.
     * When the operation fails, the transaction is rolled back and the exception is rethrown.
     *
     * @param Closure(): void $operation
     */
    public static function run(Connection $connection, bool $enabled, Closure $operation): void
    {
        if (!$enabled || $connection->isTransactionActive()) {
            $operation();

            return;
        }

        $connection->transactional($operation);
    }
}
