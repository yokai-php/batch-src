<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Doctrine\DBAL;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use TypeError;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALQueryCursorReader;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Exception\LogicException;
use Yokai\Batch\Tests\Bridge\Doctrine\DBAL\Dummy\SelectParametersLogger;
use Yokai\Batch\Tests\Bridge\Doctrine\DBAL\Dummy\SingleConnectionRegistry;

final class DoctrineDBALQueryCursorReaderTest extends DoctrineDBALTestCase
{
    private SelectParametersLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new SelectParametersLogger();
        $this->connection = DriverManager::getConnection(
            (new DsnParser())->parse(\getenv('DATABASE_URL')),
            (new Configuration())->setMiddlewares([new Middleware($this->logger)]),
        );
        $this->doctrine = new SingleConnectionRegistry($this->connection);
    }

    public function test(): void
    {
        $this->createTable('user', [
            'id' => Types::INTEGER,
            'name' => Types::STRING,
        ]);
        $this->connection->insert('user', ['id' => 1, 'name' => 'Anthony Curtis']);
        $this->connection->insert('user', ['id' => 2, 'name' => 'Paige Pritchard']);
        $this->connection->insert('user', ['id' => 3, 'name' => 'Georgia Tyler']);
        $this->connection->insert('user', ['id' => 4, 'name' => 'Annett Wechsler']);
        $this->connection->insert('user', ['id' => 5, 'name' => 'Sabine Waechter']);
        $this->connection->insert('user', ['id' => 6, 'name' => 'Patrick Hahn']);
        $this->connection->insert('user', ['id' => 7, 'name' => 'Richard Bazinet']);
        $this->connection->insert('user', ['id' => 8, 'name' => 'Jacques Lafond']);
        $this->connection->insert('user', ['id' => 9, 'name' => 'Benoît de Brisay']);

        $reader = new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            'SELECT id, name FROM user WHERE id > {after} LIMIT {limit};',
            'id',
            0,
            null,
            4, // we will take 4 records at once : 3 pages expected
        );

        self::assertSame([
            ['id' => '1', 'name' => 'Anthony Curtis'],
            ['id' => '2', 'name' => 'Paige Pritchard'],
            ['id' => '3', 'name' => 'Georgia Tyler'],
            ['id' => '4', 'name' => 'Annett Wechsler'],
            ['id' => '5', 'name' => 'Sabine Waechter'],
            ['id' => '6', 'name' => 'Patrick Hahn'],
            ['id' => '7', 'name' => 'Richard Bazinet'],
            ['id' => '8', 'name' => 'Jacques Lafond'],
            ['id' => '9', 'name' => 'Benoît de Brisay'],
        ], $this->read($reader));
        // ceil(9 / 4) pages, plus the empty page that ends the reading
        self::assertSame(['0', '4', '8', '9'], $this->afterParameters());
    }

    public function testTextColumnWithQuotes(): void
    {
        $this->createTable('customer', [
            'name' => Types::STRING,
        ]);
        $this->connection->insert('customer', ['name' => 'Adams']);
        $this->connection->insert('customer', ['name' => "O'Brien"]);
        $this->connection->insert('customer', ['name' => "O'Connor"]);
        $this->connection->insert('customer', ['name' => "O'Hara"]);
        $this->connection->insert('customer', ['name' => 'Smith']);

        $reader = new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            'SELECT name FROM customer WHERE name > {after} ORDER BY name LIMIT {limit};',
            'name',
            '',
            null,
            2,
        );

        self::assertSame([
            ['name' => 'Adams'],
            ['name' => "O'Brien"],
            ['name' => "O'Connor"],
            ['name' => "O'Hara"],
            ['name' => 'Smith'],
        ], $this->read($reader));
        self::assertSame(['', "O'Brien", "O'Hara", 'Smith'], $this->afterParameters());
    }

    #[DataProvider('dateStart')]
    public function testDateColumn(string|DateTimeInterface $start): void
    {
        $this->createTable('event', [
            'id' => Types::INTEGER,
            'created_at' => Types::DATETIME_IMMUTABLE,
        ]);
        $this->connection->insert('event', ['id' => 1, 'created_at' => '2025-12-31 23:59:59']);
        $this->connection->insert('event', ['id' => 2, 'created_at' => '2026-01-01 00:00:00']);
        $this->connection->insert('event', ['id' => 3, 'created_at' => '2026-01-01 00:00:01']);
        $this->connection->insert('event', ['id' => 4, 'created_at' => '2026-02-01 12:00:00']);
        $this->connection->insert('event', ['id' => 5, 'created_at' => '2026-03-01 08:30:00']);

        $reader = new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            'SELECT id, created_at FROM event WHERE created_at > {after} ORDER BY created_at LIMIT {limit};',
            'created_at',
            $start,
            null,
            2,
        );

        self::assertSame([
            ['id' => '3', 'created_at' => '2026-01-01 00:00:01'],
            ['id' => '4', 'created_at' => '2026-02-01 12:00:00'],
            ['id' => '5', 'created_at' => '2026-03-01 08:30:00'],
        ], $this->read($reader));
        self::assertSame(
            ['2026-01-01 00:00:00', '2026-02-01 12:00:00', '2026-03-01 08:30:00'],
            $this->afterParameters(),
        );
    }

    public static function dateStart(): Generator
    {
        yield 'DateTimeInterface' => [new DateTimeImmutable('2026-01-01 00:00:00')];
        yield 'string' => ['2026-01-01 00:00:00'];
    }

    public function testAfterPlaceholderUsedTwice(): void
    {
        $this->createTable('user', [
            'id' => Types::INTEGER,
            'name' => Types::STRING,
        ]);
        $this->connection->insert('user', ['id' => 1, 'name' => 'Anthony Curtis']);
        $this->connection->insert('user', ['id' => 2, 'name' => 'Paige Pritchard']);
        $this->connection->insert('user', ['id' => 3, 'name' => 'Georgia Tyler']);

        $reader = new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            // on SQLite, a text is always greater than a number: "{after} < 1000" requires an integer parameter
            'SELECT id, name FROM user WHERE id > {after} AND {after} < 1000 ORDER BY id LIMIT {limit};',
            'id',
            0,
            null,
            2,
        );

        self::assertSame([
            ['id' => '1', 'name' => 'Anthony Curtis'],
            ['id' => '2', 'name' => 'Paige Pritchard'],
            ['id' => '3', 'name' => 'Georgia Tyler'],
        ], $this->read($reader));
        self::assertSame(
            [[1 => '0', 2 => '0'], [1 => '2', 2 => '2'], [1 => '3', 2 => '3']],
            \array_map(fn(array $parameters) => \array_map('strval', $parameters), $this->logger->parameters),
        );
    }

    public function testQueryMustContainsAfterPlaceholder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            'SELECT * FROM some table WHERE id > 0 LIMIT {limit};',
            'id',
            0,
        );
    }

    public function testQueryMustContainsLimitPlaceholder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            'SELECT * FROM some table WHERE id > {after} LIMIT 1;',
            'id',
            0,
        );
    }

    #[DataProvider('quotedAfter')]
    public function testAfterPlaceholderMustNotBeQuoted(string $sql): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('$sql argument must not quote "{after}"');
        new DoctrineDBALQueryCursorReader($this->doctrine, $sql, 'created_at', '2026-01-01 00:00:00');
    }

    public static function quotedAfter(): Generator
    {
        yield 'single quotes' => ['SELECT * FROM event WHERE created_at > \'{after}\' LIMIT {limit};'];
        yield 'double quotes' => ['SELECT * FROM event WHERE created_at > "{after}" LIMIT {limit};'];
        yield 'backticks' => ['SELECT * FROM event WHERE created_at > `{after}` LIMIT {limit};'];
        yield 'opening quote only' => ['SELECT * FROM event WHERE created_at > \'{after} LIMIT {limit};'];
        yield 'closing quote only' => ['SELECT * FROM event WHERE created_at > {after}\' LIMIT {limit};'];
    }

    public function testFloatColumn(): void
    {
        $this->createTable('measure', [
            'value' => Types::FLOAT,
        ]);
        // a bound float would be rounded by PDO: insert values as SQL literals
        $this->connection->executeStatement(
            'INSERT INTO measure (value) VALUES (0.1), (0.30000000000000004), (0.5), (0.7);',
        );

        $reader = new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            'SELECT value FROM measure WHERE value > {after} ORDER BY value LIMIT {limit};',
            'value',
            0.0,
            null,
            1,
        );

        // the cursor 0.30000000000000004 must not be rounded to 0.3, which would read the same row again
        self::assertSame(
            [['value' => 0.1], ['value' => 0.30000000000000004], ['value' => 0.5], ['value' => 0.7]],
            $this->readAtMost($reader, 10),
        );
    }

    #[DataProvider('queryNotFilteringOnAfter')]
    public function testQueryMustFilterOnAfter(string $sql): void
    {
        $this->createTable('customer', [
            'id' => Types::INTEGER,
            'name' => Types::STRING,
        ]);
        foreach (['Adams', "O'Brien", 'Smith', 'Taylor', 'Walker'] as $idx => $name) {
            $this->connection->insert('customer', ['id' => $idx + 1, 'name' => $name]);
        }

        $reader = new DoctrineDBALQueryCursorReader($this->doctrine, $sql, 'id', 0, null, 2);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "id" column value of the last row read did not change');
        $this->readAtMost($reader, 50);
    }

    public static function queryNotFilteringOnAfter(): Generator
    {
        yield 'in a string' => [
            "SELECT id FROM customer WHERE name LIKE '%{after}%' OR id > 0 ORDER BY id LIMIT {limit};",
        ];
        yield 'in a multi lines string' => [
            "SELECT id FROM customer WHERE name > '\n{after}\n' ORDER BY id LIMIT {limit};",
        ];
        yield 'in a multi lines comment' => [
            'SELECT id FROM customer /* WHERE id > {after} */ ORDER BY id LIMIT {limit};',
        ];
        yield 'in a one line comment' => ["SELECT id FROM customer -- WHERE id > {after}\nORDER BY id LIMIT {limit};"];
        yield 'greater or equal' => ['SELECT id FROM customer WHERE id >= {after} ORDER BY id LIMIT {limit};'];
    }

    public function testStartMustBeASupportedType(): void
    {
        $this->expectException(TypeError::class);
        new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            'SELECT id, name FROM user WHERE id > {after} LIMIT {limit};',
            'id',
            [0], // neither a scalar nor a date
        );
    }

    public function testBatchMustBePositiveInteger(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            'SELECT id, name FROM user WHERE id > {after} LIMIT {limit};',
            'id',
            0,
            null,
            -1, // must be > 0
        );
    }

    public function testColumnMustBeFoundInResults(): void
    {
        $this->expectException(LogicException::class);

        $this->createTable('user', [
            'id' => Types::INTEGER,
            'name' => Types::STRING,
        ]);
        $this->connection->insert('user', ['id' => 1, 'name' => 'Anthony Curtis']);
        $this->connection->insert('user', ['id' => 2, 'name' => 'Paige Pritchard']);
        $this->connection->insert('user', ['id' => 3, 'name' => 'Georgia Tyler']);

        $reader = new DoctrineDBALQueryCursorReader(
            $this->doctrine,
            // $sql query must include $column in results
            'SELECT name FROM user WHERE id > {after} LIMIT {limit};',
            'id',
            0,
        );

        \iterator_to_array($reader->read(), false);
    }

    /**
     * @return list<array<string, string>>
     */
    private function read(DoctrineDBALQueryCursorReader $reader): array
    {
        return \array_map(
            fn(array $row) => \array_map('strval', $row),
            \iterator_to_array($reader->read()),
        );
    }

    /**
     * Read at most $max rows, so a reader that loops forever fails the test instead of hanging it.
     *
     * @return list<array<string, mixed>>
     */
    private function readAtMost(DoctrineDBALQueryCursorReader $reader, int $max): array
    {
        $read = [];
        foreach ($reader->read() as $row) {
            $read[] = $row;
            if (\count($read) > $max) {
                self::fail(\sprintf('The reader read more than %d rows.', $max));
            }
        }

        return $read;
    }

    /**
     * The value bound to the {after} parameter for each executed query, cast to string.
     *
     * @return list<string>
     */
    private function afterParameters(): array
    {
        return \array_map(
            fn(array $parameters) => \strval($parameters[1]),
            $this->logger->parameters,
        );
    }
}
