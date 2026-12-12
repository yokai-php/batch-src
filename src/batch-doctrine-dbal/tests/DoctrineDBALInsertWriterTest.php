<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Doctrine\DBAL;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Exception\TableDoesNotExist;
use Doctrine\DBAL\Types\Types;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALInsertWriter;
use Yokai\Batch\Exception\UnexpectedValueException;

final class DoctrineDBALInsertWriterTest extends DoctrineDBALTestCase
{
    public function test(): void
    {
        $this->createTable('persons', [
            'firstName' => Types::STRING,
            'lastName' => Types::STRING,
        ]);

        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');

        $writer->write([
            ['firstName' => 'John', 'lastName' => 'Doe'],
            ['firstName' => 'Jane', 'lastName' => 'Doe'],
        ]);
        self::assertSame([
            ['firstName' => 'John', 'lastName' => 'Doe'],
            ['firstName' => 'Jane', 'lastName' => 'Doe'],
        ], $this->findAll('persons'));

        $writer->write([
            ['firstName' => 'Jack', 'lastName' => 'Doe'],
        ]);
        self::assertSame([
            ['firstName' => 'John', 'lastName' => 'Doe'],
            ['firstName' => 'Jane', 'lastName' => 'Doe'],
            ['firstName' => 'Jack', 'lastName' => 'Doe'],
        ], $this->findAll('persons'));
    }

    public function testAutoDetectsColumnTypes(): void
    {
        $this->createTable('persons', [
            'id' => Types::INTEGER,
            'firstName' => Types::STRING,
        ]);

        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');

        $writer->write([
            ['id' => 1, 'firstName' => 'John'],
            ['id' => 2, 'firstName' => 'Jane'],
        ]);

        self::assertSame([
            ['id' => '1', 'firstName' => 'John'],
            ['id' => '2', 'firstName' => 'Jane'],
        ], $this->findAll('persons'));
    }

    public function testWithExplicitTypes(): void
    {
        $this->createTable('events', [
            'name' => Types::STRING,
            'occurred_at' => Types::DATETIME_IMMUTABLE,
            'active' => Types::BOOLEAN,
        ]);

        $writer = new DoctrineDBALInsertWriter(
            $this->doctrine,
            'events',
            types: [
                'occurred_at' => Types::DATETIME_IMMUTABLE,
                'active' => Types::BOOLEAN,
            ],
        );

        $writer->write([
            ['name' => 'signup', 'occurred_at' => new \DateTimeImmutable('2024-01-15 10:00:00'), 'active' => true],
            ['name' => 'logout', 'occurred_at' => new \DateTimeImmutable('2024-01-16 08:30:00'), 'active' => false],
        ]);

        self::assertSame([
            ['name' => 'signup', 'occurred_at' => '2024-01-15 10:00:00', 'active' => '1'],
            ['name' => 'logout', 'occurred_at' => '2024-01-16 08:30:00', 'active' => '0'],
        ], $this->findAll('events'));
    }

    public function testItemNotAnArray(): void
    {
        $this->createTable('persons', [
            'firstName' => Types::STRING,
            'lastName' => Types::STRING,
        ]);
        $this->expectException(UnexpectedValueException::class);
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');
        $writer->write(['string']);
    }

    public function testTableDoesNotExists(): void
    {
        $this->expectException(TableDoesNotExist::class);
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');
        $writer->write([
            ['firstName' => 'John', 'lastName' => 'Doe'],
            ['firstName' => 'Jane', 'lastName' => 'Doe'],
        ]);
    }

    public function testWritesEachBatchInATransaction(): void
    {
        $this->createPersonsTableWithPrimaryKey();
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');

        $writer->write([
            ['id' => 1, 'name' => 'John'],
            ['id' => 2, 'name' => 'Jane'],
        ]);
        self::assertSame(0, $this->connection->getTransactionNestingLevel());

        try {
            $writer->write([
                ['id' => 3, 'name' => 'Jack'],
                ['id' => 4, 'name' => 'Jill'],
                ['id' => 1, 'name' => 'John again'],
            ]);
            self::fail('The batch should have failed.');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([
            ['id' => '1', 'name' => 'John'],
            ['id' => '2', 'name' => 'Jane'],
        ], $this->findAll('persons'));
    }

    public function testInvalidItemRollsBackTheBatch(): void
    {
        $this->createPersonsTableWithPrimaryKey();
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');

        try {
            $writer->write([
                ['id' => 1, 'name' => 'John'],
                'not an array',
            ]);
            self::fail('The batch should have failed.');
        } catch (UnexpectedValueException) {
        }

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([], $this->findAll('persons'));
    }

    public function testWithoutTransaction(): void
    {
        $this->createPersonsTableWithPrimaryKey();
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons', transactional: false);

        try {
            $writer->write([
                ['id' => 1, 'name' => 'John'],
                ['id' => 2, 'name' => 'Jane'],
                ['id' => 1, 'name' => 'John again'],
            ]);
            self::fail('The batch should have failed.');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([
            ['id' => '1', 'name' => 'John'],
            ['id' => '2', 'name' => 'Jane'],
        ], $this->findAll('persons'));
    }

    public function testJoinsTheTransactionOfTheCaller(): void
    {
        $this->createPersonsTableWithPrimaryKey();
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');

        $this->connection->beginTransaction();
        $writer->write([
            ['id' => 1, 'name' => 'John'],
            ['id' => 2, 'name' => 'Jane'],
        ]);
        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        self::assertCount(2, $this->findAll('persons'));
        $this->connection->rollBack();

        self::assertSame([], $this->findAll('persons'));
    }

    public function testFailureInTheTransactionOfTheCaller(): void
    {
        $this->createPersonsTableWithPrimaryKey();
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');

        $this->connection->beginTransaction();

        try {
            $writer->write([
                ['id' => 1, 'name' => 'John'],
                ['id' => 1, 'name' => 'John again'],
            ]);
            self::fail('The batch should have failed.');
        } catch (UniqueConstraintViolationException) {
        }

        // the transaction belongs to the caller: the writer neither rolled it back nor marked it rollback only
        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        self::assertFalse($this->connection->isRollbackOnly());
        $this->connection->rollBack();

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([], $this->findAll('persons'));
    }

    public function testCallerCommitsAfterAFailure(): void
    {
        $this->createPersonsTableWithPrimaryKey();
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');

        $this->connection->beginTransaction();

        try {
            $writer->write([
                ['id' => 1, 'name' => 'John'],
                ['id' => 2, 'name' => 'Jane'],
                ['id' => 1, 'name' => 'John again'],
            ]);
            self::fail('The batch should have failed.');
        } catch (UniqueConstraintViolationException) {
        }
        $this->connection->commit();

        // the writer joined the transaction of the caller: the rows written before the failure are committed with it
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([
            ['id' => '1', 'name' => 'John'],
            ['id' => '2', 'name' => 'Jane'],
        ], $this->findAll('persons'));
    }

    public function testDatabaseRollsBackTheTransactionOnItsOwn(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('"ON CONFLICT ROLLBACK" is specific to SQLite.');
        }

        // like a deadlock with MySQL, the conflict makes SQLite roll back the whole transaction on its own
        $this->connection->executeStatement(
            'CREATE TABLE persons (id INTEGER NOT NULL PRIMARY KEY ON CONFLICT ROLLBACK, name VARCHAR(255) NOT NULL)',
        );
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');

        try {
            $writer->write([
                ['id' => 1, 'name' => 'John'],
                ['id' => 1, 'name' => 'John again'],
            ]);
            self::fail('The batch should have failed.');
        } catch (\Throwable $exception) {
            // the original exception is rethrown, not the one of the failed rollback
            self::assertInstanceOf(UniqueConstraintViolationException::class, $exception);
            self::assertStringContainsString('UNIQUE constraint failed: persons.id', $exception->getMessage());
        }

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([], $this->findAll('persons'));

        $writer->write([
            ['id' => 1, 'name' => 'John'],
        ]);
        self::assertSame([
            ['id' => '1', 'name' => 'John'],
        ], $this->findAll('persons'));
    }

    public function testItemWithNonStringColumnName(): void
    {
        $this->createTable('persons', [
            'firstName' => Types::STRING,
            'lastName' => Types::STRING,
        ]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Column names must be strings.');
        $writer = new DoctrineDBALInsertWriter($this->doctrine, 'persons');
        $writer->write([['John', 'Doe']]);
    }

    private function createPersonsTableWithPrimaryKey(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE persons (id INTEGER NOT NULL PRIMARY KEY, name VARCHAR(255) NOT NULL)',
        );
    }
}
