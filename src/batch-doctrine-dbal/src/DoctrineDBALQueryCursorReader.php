<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Doctrine\DBAL;

use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ConnectionRegistry;
use Generator;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Exception\LogicException;
use Yokai\Batch\Job\Item\ItemReaderInterface;

/**
 * This {@see ItemReaderInterface} executes an SQL query to a Doctrine connection,
 * and iterate over each result as an item.
 *
 * Use this reader when you are iterating over large data sets with lots of page,
 * and expecting good querying performance.
 * {@see https://medium.com/swlh/how-to-implement-cursor-pagination-like-a-pro-513140b65f32}
 *
 * The $sql query must be something like
 *  SELECT id, email, name FROM user WHERE id > {after} ORDER BY id LIMIT {limit}
 * In that case, {@see DoctrineDBALQueryCursorReader::$column} argument should be "id",
 * and if id is a numeric column {@see DoctrineDBALQueryCursorReader::$start} should be 0.
 *
 * The {after} placeholder is bound as a query parameter: first with the start value,
 * then with the column value of the last row read. Whatever the column type, never quote it:
 *  SELECT * FROM event WHERE created_at > {after} ORDER BY created_at LIMIT {limit}
 * with a {@see DateTimeInterface} start value, formatted with the database platform date time format.
 * The query is executed with a parameter: Doctrine parses it, and a literal "?" must be written "??".
 *
 * If the column value of the last row read does not change from a page to the next one,
 * the query does not filter on {after} and would loop forever: the reader throws a {@see LogicException}.
 */
final readonly class DoctrineDBALQueryCursorReader implements ItemReaderInterface
{
    private Connection $connection;
    private string $sql;

    public function __construct(
        ConnectionRegistry $doctrine,
        string $sql,
        private string $column,
        private int|float|string|DateTimeInterface $start,
        string|null $connection = null,
        private int $batch = 500,
    ) {
        if (!\str_contains($sql, '{after}') || !\str_contains($sql, '{limit}')) {
            throw new InvalidArgumentException(
                \sprintf('%s $sql argument must contains "{after}" and "{limit}" for pagination.', __METHOD__),
            );
        }
        if (\preg_match('/[\'"`]\{after\}|\{after\}[\'"`]/', $sql) === 1) {
            throw new InvalidArgumentException(
                \sprintf(
                    '%s $sql argument must not quote "{after}": it is bound as a query parameter.'
                    . ' Write "> {after}" instead of "> \'{after}\'", see UPGRADE-1.0.md.',
                    __METHOD__,
                ),
            );
        }
        if ($batch <= 0) {
            throw new InvalidArgumentException(
                \sprintf('%s $batch argument must be a positive integer.', __METHOD__),
            );
        }

        $this->sql = \strtr($sql, ['{after}' => ':after', '{limit}' => (string)$batch]);

        $connection ??= $doctrine->getDefaultConnectionName();
        /** @var Connection $connection */
        $connection = $doctrine->getConnection($connection);
        $this->connection = $connection;
    }

    /**
     * @return Generator<array<string, string>>
     */
    public function read(): Generator
    {
        $cursor = $this->start;

        do {
            $after = $cursor;
            if ($after instanceof DateTimeInterface) {
                $after = $after->format($this->connection->getDatabasePlatform()->getDateTimeFormatString());
            } elseif (\is_float($after)) {
                // a string cast would round the value to the "precision" ini setting (14 digits by default)
                $after = \sprintf('%.17g', $after);
            }

            $statement = $this->connection->executeQuery(
                $this->sql,
                ['after' => $after],
                ['after' => \is_int($after) ? ParameterType::INTEGER : ParameterType::STRING],
            );

            /** @var array<array<string, string>> $rows */
            $rows = $statement->fetchAllAssociative();

            $lastRowIdx = \array_key_last($rows);
            if ($lastRowIdx !== null) {
                if (!isset($rows[$lastRowIdx][$this->column])) {
                    throw new LogicException(
                        \sprintf('Query must include "%s" column in results.', $this->column),
                    );
                }
                if ($rows[$lastRowIdx][$this->column] === $cursor) {
                    throw new LogicException(
                        \sprintf(
                            'The "%s" column value of the last row read did not change from a page to the next one:'
                            . ' the query must filter on an unquoted "{after}", like "%s > {after}".',
                            $this->column,
                            $this->column,
                        ),
                    );
                }
                $cursor = $rows[$lastRowIdx][$this->column];
            }

            foreach ($rows as $row) {
                yield $row;
            }
        } while ($lastRowIdx !== null);
    }
}
