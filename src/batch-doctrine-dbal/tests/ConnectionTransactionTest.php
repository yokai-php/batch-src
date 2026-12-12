<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Doctrine\DBAL;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Bridge\Doctrine\DBAL\ConnectionTransaction;

final class ConnectionTransactionTest extends TestCase
{
    public function testJoinsTheImplicitTransactionWhenNotInAutoCommitMode(): void
    {
        $configuration = new Configuration();
        $configuration->setAutoCommit(false);
        $connection = DriverManager::getConnection(
            (new DsnParser())->parse(\getenv('DATABASE_URL')),
            $configuration,
        );
        // the connection is not open yet: no transaction is active
        self::assertFalse($connection->isTransactionActive());

        $level = null;
        ConnectionTransaction::run($connection, true, function () use ($connection, &$level): void {
            $connection->executeQuery('SELECT 1');
            $level = $connection->getTransactionNestingLevel();
        });

        // opening the connection started the implicit transaction, and no other transaction was opened in it
        self::assertSame(1, $level);
        // the implicit transaction is left to the caller
        self::assertSame(1, $connection->getTransactionNestingLevel());
    }
}
