<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Doctrine\DBAL;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALUpsert;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALUpsertWriter;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\NullJobExecutionLogger;

final class DoctrineDBALUpsertWriterTest extends DoctrineDBALTestCase
{
    public function test(): void
    {
        $this->createTable('food', [
            'id' => Types::INTEGER,
            'type' => Types::STRING,
            'name' => Types::STRING,
        ]);
        $this->createTable('restaurant', [
            'id' => Types::INTEGER,
            'type' => Types::STRING,
            'name' => Types::STRING,
        ]);

        $writer = new DoctrineDBALUpsertWriter($this->doctrine);
        $writer->setJobExecution(
            $execution = JobExecution::createRoot('123', 'testing', new InMemoryJobExecutionLogger(new SystemClock())),
        );

        $writer->write([
            new DoctrineDBALUpsert('food', ['id' => 1, 'type' => 'fruit', 'name' => 'Tomatoes']),
            new DoctrineDBALUpsert('food', ['id' => 2, 'type' => 'meet', 'name' => 'Bacon']),
            new DoctrineDBALUpsert('restaurant', ['id' => 1, 'type' => 'French', 'name' => 'Chez Michel']),
            new DoctrineDBALUpsert('restaurant', ['id' => 2, 'type' => 'American', 'name' => 'Guy\'s Diner']),
            new DoctrineDBALUpsert('food', ['name' => 'Tomato'], ['id' => 1]),
        ]);
        self::assertSame([
            ['id' => '1', 'type' => 'fruit', 'name' => 'Tomato'],
            ['id' => '2', 'type' => 'meet', 'name' => 'Bacon'],
        ], $this->findAll('food'));
        self::assertSame([
            ['id' => '1', 'type' => 'French', 'name' => 'Chez Michel'],
            ['id' => '2', 'type' => 'American', 'name' => 'Guy\'s Diner'],
        ], $this->findAll('restaurant'));

        $warnings = $execution->getWarnings();
        self::assertCount(0, $warnings);

        $writer->write([
            new DoctrineDBALUpsert('food', ['id' => 3, 'type' => 'fruit', 'name' => 'Bananas']),
            new DoctrineDBALUpsert('food', ['name' => 'Banana'], ['type' => 'fruit']),
        ]);
        self::assertSame([
            ['id' => '1', 'type' => 'fruit', 'name' => 'Banana'],
            ['id' => '2', 'type' => 'meet', 'name' => 'Bacon'],
            ['id' => '3', 'type' => 'fruit', 'name' => 'Banana'],
        ], $this->findAll('food'));
        self::assertSame([
            ['id' => '1', 'type' => 'French', 'name' => 'Chez Michel'],
            ['id' => '2', 'type' => 'American', 'name' => 'Guy\'s Diner'],
        ], $this->findAll('restaurant')); // same as first (table should not have been updated)

        // because we asked for an update of "food" table "where type = fruit"
        // and because there is 2 records matching this criteria, a warning should have been added
        $warnings = $execution->getWarnings();
        self::assertCount(1, $warnings);
        self::assertSame('Update affected more than one line.', $warnings[0]->getMessage());
        // Not about an item: the warning is logged with its message only
        self::assertStringEndsWith(
            'WARNING: Update affected more than one line. []' . \PHP_EOL,
            $execution->getLogger()->getLogsContent(),
        );
        // The default warning policy reduces the context: the identity is encoded in JSON
        self::assertSame(
            ['table' => 'food', 'identity' => '{"type":"fruit"}', 'count' => 2],
            $warnings[0]->getContext(),
        );
    }

    public function testWritesEachBatchInATransaction(): void
    {
        $this->createFoodTable();
        $writer = new DoctrineDBALUpsertWriter($this->doctrine);
        $writer->setJobExecution($execution = JobExecution::createRoot('123', 'testing', new NullJobExecutionLogger()));

        $writer->write([
            new DoctrineDBALUpsert('food', ['id' => 1, 'type' => 'fruit', 'name' => 'Tomatoes']),
            new DoctrineDBALUpsert('food', ['id' => 2, 'type' => 'fruit', 'name' => 'Bananas']),
        ]);
        self::assertSame(0, $this->connection->getTransactionNestingLevel());

        try {
            $writer->write([
                new DoctrineDBALUpsert('food', ['id' => 3, 'type' => 'meat', 'name' => 'Bacon']),
                new DoctrineDBALUpsert('food', ['name' => 'Fruit'], ['type' => 'fruit']),
                'not an upsert',
            ]);
            self::fail('The batch should have failed.');
        } catch (UnexpectedValueException) {
        }

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([
            ['id' => '1', 'type' => 'fruit', 'name' => 'Tomatoes'],
            ['id' => '2', 'type' => 'fruit', 'name' => 'Bananas'],
        ], $this->findAll('food'));
        // the warning is not part of the transaction: it stays, although the update was rolled back
        $warnings = $execution->getWarnings();
        self::assertCount(1, $warnings);
        self::assertSame('Update affected more than one line.', $warnings[0]->getMessage());
    }

    public function testWithoutTransaction(): void
    {
        $this->createFoodTable();
        $writer = new DoctrineDBALUpsertWriter($this->doctrine, transactional: false);

        try {
            $writer->write([
                new DoctrineDBALUpsert('food', ['id' => 1, 'type' => 'fruit', 'name' => 'Tomatoes']),
                new DoctrineDBALUpsert('food', ['id' => 2, 'type' => 'meat', 'name' => 'Bacon']),
                new DoctrineDBALUpsert('food', ['id' => 1, 'type' => 'fruit', 'name' => 'Tomatoes again']),
            ]);
            self::fail('The batch should have failed.');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([
            ['id' => '1', 'type' => 'fruit', 'name' => 'Tomatoes'],
            ['id' => '2', 'type' => 'meat', 'name' => 'Bacon'],
        ], $this->findAll('food'));
    }

    public function testJoinsTheTransactionOfTheCaller(): void
    {
        $this->createFoodTable();
        $writer = new DoctrineDBALUpsertWriter($this->doctrine);

        $this->connection->beginTransaction();
        $writer->write([
            new DoctrineDBALUpsert('food', ['id' => 1, 'type' => 'fruit', 'name' => 'Tomatoes']),
            new DoctrineDBALUpsert('food', ['id' => 2, 'type' => 'meat', 'name' => 'Bacon']),
        ]);
        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        self::assertCount(2, $this->findAll('food'));

        try {
            $writer->write([
                new DoctrineDBALUpsert('food', ['id' => 3, 'type' => 'fruit', 'name' => 'Bananas']),
                new DoctrineDBALUpsert('food', ['id' => 1, 'type' => 'fruit', 'name' => 'Tomatoes again']),
            ]);
            self::fail('The batch should have failed.');
        } catch (UniqueConstraintViolationException) {
        }

        // the transaction belongs to the caller: the writer neither rolled it back nor marked it rollback only
        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        self::assertFalse($this->connection->isRollbackOnly());
        $this->connection->rollBack();

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([], $this->findAll('food'));
    }

    public function testMustBeUsedWithModelObject(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $writer = new DoctrineDBALUpsertWriter($this->doctrine);
        $writer->write(['anything else but an instance of ' . DoctrineDBALUpsert::class]);
    }

    private function createFoodTable(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE food (id INTEGER NOT NULL PRIMARY KEY, type VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL)',
        );
    }
}
