<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Doctrine\DBAL;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Name;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\NamedObject;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ConnectionRegistry;
use Generator;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\CannotDeleteLogsException;
use Yokai\Batch\Exception\CannotRemoveJobExecutionException;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\Exception\RuntimeException;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\ConditionalJobExecutionStorageInterface;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\Query;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Storage\SetupableJobExecutionStorageInterface;
use Yokai\Batch\Storage\SortDirection;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

/**
 * This {@see JobExecutionStorageInterface} will store
 * {@see JobExecution} in an SQL database using doctrine/dbal.
 *
 * Removing a {@see JobExecution} also deletes its logs, with the {@see JobExecutionLoggerFactoryInterface}.
 * When purging, only logs references up to 255 characters are read: longer values are logs contents
 * (stored by the in-memory logger), that go away with the rows.
 *
 * A stop request is kept in the "stop_requested_at" column, that {@see DoctrineDBALJobExecutionStorage::store()}
 * never writes: the process that runs the job cannot remove a request written meanwhile by another process.
 * A job execution that is pending or running is stored only if the one stored is pending or running too,
 * decided in the UPDATE statement: an execution that has ended in another process is never stored back as running.
 * {@see DoctrineDBALJobExecutionStorage::storeIfRunning()} decides the same way.
 *
 * @phpstan-import-type RowData from JobExecutionRowNormalizer
 * @phpstan-import-type OverviewRowData from JobExecutionRowNormalizer
 */
final class DoctrineDBALJobExecutionStorage implements
    QueryableJobExecutionStorageInterface,
    SetupableJobExecutionStorageInterface,
    StoppableJobExecutionStorageInterface,
    ConditionalJobExecutionStorageInterface
{
    private const DEFAULT_OPTIONS = [
        'table' => 'yokai_batch_job_execution',
        'connection' => null,
    ];

    /**
     * The columns read by {@see DoctrineDBALJobExecutionStorage::overview()}.
     */
    private const OVERVIEW_COLUMNS = ['id', 'job_name', 'status', 'start_time', 'end_time', 'launched_at'];

    /**
     * Logs references are short (a relative file path, for instance), unlike logs contents.
     */
    private const MAX_LOGS_REFERENCE_LENGTH = 255;

    /**
     * Number of logs references read at once when purging.
     */
    private const PURGE_BATCH_SIZE = 1000;

    private readonly Connection $connection;
    private readonly string $table;
    private JobExecutionRowNormalizer $normalizer;

    /**
     * @param array{connection?: string, table?: string} $options
     */
    public function __construct(
        ConnectionRegistry $doctrine,
        private JobExecutionLoggerFactoryInterface $loggerFactory,
        array $options,
    ) {
        $options = \array_filter($options) + self::DEFAULT_OPTIONS;
        $options['connection'] ??= $doctrine->getDefaultConnectionName();

        $this->table = $options['table'];

        /** @var Connection $connection */
        $connection = $doctrine->getConnection($options['connection']);
        $this->connection = $connection;
    }

    /**
     * Create required table for this storage.
     */
    public function setup(): void
    {
        $assetFilter = $this->connection->getConfiguration()->getSchemaAssetsFilter();
        $this->connection->getConfiguration()->setSchemaAssetsFilter(function (string|AbstractAsset $table) {
            $table = $table instanceof AbstractAsset ? $this->getAssetName($table) : $table;

            return $table === $this->table;
        });

        $schemaManager = $this->connection->createSchemaManager();
        $comparator = $schemaManager->createComparator();
        $fromSchema = $schemaManager->introspectSchema();
        $toSchema = $this->getSchema();
        $schemaDiff = $comparator->compareSchemas($fromSchema, $toSchema);
        $platform = $this->connection->getDatabasePlatform();
        $schemaDiffQueries = $platform->getAlterSchemaSQL($schemaDiff);

        foreach ($schemaDiffQueries as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->connection->getConfiguration()->setSchemaAssetsFilter($assetFilter);
    }

    public function store(JobExecution $execution): void
    {
        try {
            try {
                $this->fetchRow($execution->getJobName(), $execution->getId());
                $stored = true;
            } catch (RuntimeException) {
                $stored = false;
            }

            $data = $this->toRow($execution);

            if (!$stored) {
                $this->connection->insert($this->table, $data, $this->types());
            } elseif ($execution->getStatus()->isFinished()) {
                $this->connection->update($this->table, $data, $this->identity($execution), $this->types());
            } else {
                $this->updateUnlessFinished($execution, $data);
            }
        } catch (JobExecutionAlreadyFinishedException $exception) {
            throw $exception;
        } catch (RuntimeException|DBALException $exception) {
            throw new CannotStoreJobExecutionException($execution->getJobName(), $execution->getId(), $exception);
        }
    }

    public function storeIfRunning(JobExecution $execution): bool
    {
        try {
            return $this->updateWhereStatus($this->toRow($execution), [BatchStatus::Running]) > 0;
        } catch (DBALException $exception) {
            throw new CannotStoreJobExecutionException($execution->getJobName(), $execution->getId(), $exception);
        }
    }

    public function requestStop(string $jobName, string $executionId, DateTimeInterface $requestedAt): bool
    {
        $types = [
            'requestedAt' => $requestedAt instanceof DateTimeImmutable ? Types::DATETIME_IMMUTABLE : Types::DATETIME_MUTABLE,
            'jobName' => Types::STRING,
            'id' => Types::STRING,
        ];

        try {
            // Fails if the job execution is not stored
            $this->fetchStopRequestedAt($jobName, $executionId);

            // Each statement changes the row only if the status stored allows it, whatever the copies of the execution
            $qb = $this->connection->createQueryBuilder();
            $qb->update($this->table)
                ->set('stop_requested_at', ':requestedAt')
                ->where($qb->expr()->eq('job_name', ':jobName'))
                ->andWhere($qb->expr()->eq('id', ':id'))
                // A request already recorded is kept, a job execution that has ended is not changed
                ->andWhere($qb->expr()->isNull('stop_requested_at'))
                ->andWhere($qb->expr()->in('status', ':statuses'));
            $this->connection->executeStatement(
                $qb->getSQL(),
                [
                    'requestedAt' => $requestedAt,
                    'jobName' => $jobName,
                    'id' => $executionId,
                    'statuses' => [BatchStatus::Pending->value, BatchStatus::Running->value],
                ],
                $types + ['statuses' => ArrayParameterType::INTEGER],
            );

            $qb = $this->connection->createQueryBuilder();
            $qb->update($this->table)
                ->set('status', ':stopped')
                ->set('end_time', ':requestedAt')
                ->where($qb->expr()->eq('job_name', ':jobName'))
                ->andWhere($qb->expr()->eq('id', ':id'))
                ->andWhere($qb->expr()->eq('status', ':pending'));
            $stopped = $this->connection->executeStatement(
                $qb->getSQL(),
                [
                    'stopped' => BatchStatus::Stopped->value,
                    'requestedAt' => $requestedAt,
                    'jobName' => $jobName,
                    'id' => $executionId,
                    'pending' => BatchStatus::Pending->value,
                ],
                $types + ['stopped' => Types::INTEGER, 'pending' => Types::INTEGER],
            );

            return $stopped > 0;
        } catch (RuntimeException|DBALException $exception) {
            throw new CannotStoreJobExecutionException($jobName, $executionId, $exception);
        }
    }

    public function isStopRequested(string $jobName, string $executionId): bool
    {
        try {
            return $this->fetchStopRequestedAt($jobName, $executionId) !== null;
        } catch (RuntimeException) {
            return false;
        } catch (DBALException $exception) {
            throw RuntimeException::error($exception, 'Cannot read the stop request of a job execution.');
        }
    }

    /**
     * Remove the execution, after its logs.
     * The logs are deleted even when the execution is not stored (anymore):
     * the storage does not check that a row exists before.
     */
    public function remove(JobExecution $execution): void
    {
        try {
            // Logs first: if they cannot be deleted, the job execution stays, and its removal can be tried again.
            // Child job executions share the logs of their root job execution.
            if ($execution->getParentExecution() === null) {
                $this->loggerFactory->delete($execution->getLogger()->getReference());
            }
            $this->connection->delete($this->table, $this->identity($execution));
        } catch (DBALException|CannotDeleteLogsException $exception) {
            throw new CannotRemoveJobExecutionException($execution->getJobName(), $execution->getId(), $exception);
        }
    }

    public function retrieve(string $jobName, string $executionId): JobExecution
    {
        try {
            $row = $this->fetchRow($jobName, $executionId);
        } catch (RuntimeException|DBALException $exception) {
            throw new JobExecutionNotFoundException($jobName, $executionId, $exception);
        }

        return $this->fromRow($row);
    }

    public function list(string $jobName): iterable
    {
        $qb = $this->connection->createQueryBuilder();
        $qb->select('*')
            ->from($this->table)
            ->where($qb->expr()->eq('job_name', ':jobName'));

        yield from $this->queryList($qb->getSQL(), ['jobName' => $jobName], ['jobName' => Types::STRING]);
    }

    public function query(Query $query): iterable
    {
        [$sql, $queryParameters, $queryTypes] = $this->buildListQuery($query, '*');

        yield from $this->queryList($sql, $queryParameters, $queryTypes);
    }

    public function overview(Query $query): iterable
    {
        [$sql, $queryParameters, $queryTypes] = $this->buildListQuery($query, ...self::OVERVIEW_COLUMNS);

        $statement = $this->connection->executeQuery($sql, $queryParameters, $queryTypes);

        while ($row = $statement->fetchAssociative()) {
            /** @var OverviewRowData $row */
            yield $this->getNormalizer()->overviewFromRow($row);
        }

        $statement->free();
    }

    public function count(Query $query): int
    {
        $qb = $this->connection->createQueryBuilder();
        $qb->select('count(*)')
            ->from($this->table);

        [$queryParameters, $queryTypes] = $this->addWheres($query, $qb);

        /** @var int $result */
        $result = $this->connection->executeQuery($qb->getSQL(), $queryParameters, $queryTypes)->fetchOne();

        return $result;
    }

    /**
     * Delete the matching executions by batches, ordered by id, so they are never all loaded in memory:
     * for each batch, the logs of the executions read, then these executions only, by their ids.
     * An execution that starts to match the query while the purge runs (a job execution that ends,
     * when purging by status) is either read in a later batch, and deleted with its logs, or left as it is:
     * an execution is never deleted without its logs.
     *
     * Limit: the database computes the length of the logs column of every matching row,
     * even when it contains the logs themselves (with the in-memory logger).
     */
    public function purge(Query $query): void
    {
        // Only logs references are read: longer values are logs contents, that go away with the rows.
        $qb = $this->connection->createQueryBuilder();
        $qb->select(
            'id',
            \sprintf(
                'CASE WHEN %s <= %d THEN logs ELSE NULL END AS logs_reference',
                $this->connection->getDatabasePlatform()->getLengthExpression('logs'),
                self::MAX_LOGS_REFERENCE_LENGTH,
            ),
        )
            ->from($this->table);
        [$queryParameters, $queryTypes] = $this->addWheres($query, $qb);
        $qb->andWhere($qb->expr()->gt('id', ':lastId'))
            ->orderBy('id', 'asc')
            ->setMaxResults(self::PURGE_BATCH_SIZE);
        $queryTypes['lastId'] = Types::STRING;

        $delete = $this->connection->createQueryBuilder();
        $delete->delete($this->table)
            ->where($delete->expr()->in('id', ':ids'));

        $lastId = '';
        do {
            $queryParameters['lastId'] = $lastId;
            /** @var list<array{id: string, logs_reference: string|null}> $rows */
            $rows = $this->connection->executeQuery($qb->getSQL(), $queryParameters, $queryTypes)
                ->fetchAllAssociative();
            if ($rows === []) {
                break;
            }

            // Logs first: if some cannot be deleted, the job executions of this batch stay,
            // and the purge can be tried again.
            $ids = [];
            foreach ($rows as $row) {
                if ($row['logs_reference'] !== null) {
                    $this->loggerFactory->delete($row['logs_reference']);
                }
                $ids[] = $lastId = $row['id'];
            }

            // Then the job executions read, and only them.
            $this->connection->executeStatement(
                $delete->getSQL(),
                ['ids' => $ids],
                ['ids' => ArrayParameterType::STRING],
            );
        } while (\count($rows) === self::PURGE_BATCH_SIZE);
    }

    private function getSchema(): Schema
    {
        $schema = new Schema();
        $table = $schema->createTable($this->table);
        $table->addColumn('id', Types::STRING)
            ->setLength(128);
        $table->addColumn('job_name', Types::STRING)
            ->setLength(255);
        $table->addColumn('status', Types::INTEGER);
        $table->addColumn('parameters', Types::JSON);
        $table->addColumn('start_time', Types::DATETIME_IMMUTABLE)
            ->setNotnull(false);
        $table->addColumn('end_time', Types::DATETIME_IMMUTABLE)
            ->setNotnull(false);
        $table->addColumn('launched_at', Types::DATETIME_IMMUTABLE)
            ->setNotnull(false);
        $table->addColumn('stop_requested_at', Types::DATETIME_IMMUTABLE)
            ->setNotnull(false);
        $table->addColumn('heartbeat_at', Types::DATETIME_IMMUTABLE)
            ->setNotnull(false);
        $table->addColumn('summary', Types::JSON);
        $table->addColumn('failures', Types::JSON);
        $table->addColumn('warnings', Types::JSON);
        $table->addColumn('child_executions', Types::JSON);
        $table->addColumn('logs', Types::TEXT);
        // @phpstan-ignore function.alreadyNarrowedType (method was added in doctrine/dbal 4.3, and we support ^4.0)
        if (\method_exists($table, 'addPrimaryKeyConstraint')) {
            $table->addPrimaryKeyConstraint(
                new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], false),
            );
        } else {
            // deprecated method, untested in latest versions
            $table->setPrimaryKey(['id']); // @codeCoverageIgnore
        }
        $table->addIndex(['job_name']);
        $table->addIndex(['status']);
        $table->addIndex(['start_time']);
        $table->addIndex(['end_time']);
        $table->addIndex(['launched_at']);
        $table->addIndex(['heartbeat_at']);

        return $schema;
    }

    /**
     * @return array<string, string>
     */
    private function types(): array
    {
        return [
            'id' => Types::STRING,
            'job_name' => Types::STRING,
            'status' => Types::INTEGER,
            'parameters' => Types::JSON,
            'start_time' => Types::DATETIME_IMMUTABLE,
            'end_time' => Types::DATETIME_IMMUTABLE,
            'launched_at' => Types::DATETIME_IMMUTABLE,
            'heartbeat_at' => Types::DATETIME_IMMUTABLE,
            'summary' => Types::JSON,
            'failures' => Types::JSON,
            'warnings' => Types::JSON,
            'child_executions' => Types::JSON,
            'logs' => Types::TEXT,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function identity(JobExecution $execution): array
    {
        return [
            'job_name' => $execution->getJobName(),
            'id' => $execution->getId(),
        ];
    }

    /**
     * @return RowData
     * @throws DBALException
     */
    private function fetchRow(string $jobName, string $id): array
    {
        $qb = $this->connection->createQueryBuilder();
        $qb->select('*')
            ->from($this->table)
            ->where($qb->expr()->eq('job_name', ':jobName'))
            ->andWhere($qb->expr()->eq('id', ':id'))
            ->setMaxResults(1);

        $statement = $this->connection->executeQuery(
            $qb->getSQL(),
            ['jobName' => $jobName, 'id' => $id],
            ['jobName' => Types::STRING, 'id' => Types::STRING],
        );

        /** @var RowData|null $row */
        $row = $statement->fetchAllAssociative()[0] ?? null;

        if ($row === null) {
            throw new RuntimeException(\sprintf('No row found for job %s#%s.', $jobName, $id));
        }

        return $row;
    }

    /**
     * Update the row of an execution that is pending or running, only if the status stored is pending or running too,
     * in the same statement: an execution that has ended in another process is never stored back as running.
     *
     * @param array<string, mixed> $data
     *
     * @throws JobExecutionAlreadyFinishedException If the execution stored has ended.
     * @throws RuntimeException If there is no row anymore.
     * @throws DBALException
     */
    private function updateUnlessFinished(JobExecution $execution, array $data): void
    {
        if ($this->updateWhereStatus($data, [BatchStatus::Pending, BatchStatus::Running]) > 0) {
            return;
        }

        // No row changed: the execution has ended, or the row was already as given (some platforms, as MySQL,
        // count the rows changed, not the rows matched). Only read on this rare path, after the write.
        /** @var int|string $value */
        $value = $this->fetchColumn('status', $execution->getJobName(), $execution->getId());
        $status = BatchStatus::from((int)$value);
        if ($status->isFinished()) {
            throw new JobExecutionAlreadyFinishedException($execution->getJobName(), $execution->getId(), $status);
        }
    }

    /**
     * Update the row of an execution, only if its status stored is one of these, in the same statement.
     *
     * @param array<string, mixed> $data
     * @param list<BatchStatus>    $statuses
     *
     * @return int The number of rows changed: some platforms, as MySQL, do not count a row left as it was.
     *
     * @throws DBALException
     */
    private function updateWhereStatus(array $data, array $statuses): int
    {
        $qb = $this->connection->createQueryBuilder();
        $qb->update($this->table);
        foreach (\array_keys($data) as $column) {
            $qb->set($column, ':' . $column);
        }
        $qb->where($qb->expr()->eq('job_name', ':job_name'))
            ->andWhere($qb->expr()->eq('id', ':id'))
            ->andWhere($qb->expr()->in('status', ':expected_statuses'));

        return (int)$this->connection->executeStatement(
            $qb->getSQL(),
            $data + ['expected_statuses' => \array_map(fn(BatchStatus $status) => $status->value, $statuses)],
            $this->types() + ['expected_statuses' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Only the "stop_requested_at" column of a row: the cheapest read, for a job that is running.
     *
     * @throws RuntimeException If there is no row.
     * @throws DBALException
     */
    private function fetchStopRequestedAt(string $jobName, string $id): string|null
    {
        /** @var string|null */
        return $this->fetchColumn('stop_requested_at', $jobName, $id);
    }

    /**
     * Only one column of a row.
     *
     * @throws RuntimeException If there is no row.
     * @throws DBALException
     */
    private function fetchColumn(string $column, string $jobName, string $id): mixed
    {
        $qb = $this->connection->createQueryBuilder();
        $qb->select($column)
            ->from($this->table)
            ->where($qb->expr()->eq('job_name', ':jobName'))
            ->andWhere($qb->expr()->eq('id', ':id'));

        $values = $this->connection->executeQuery(
            $qb->getSQL(),
            ['jobName' => $jobName, 'id' => $id],
            ['jobName' => Types::STRING, 'id' => Types::STRING],
        )->fetchFirstColumn();

        if ($values === []) {
            throw new RuntimeException(\sprintf('No row found for job %s#%s.', $jobName, $id));
        }

        return $values[0];
    }

    /**
     * @param array<string, mixed>                     $parameters
     * @param array<string, string|ArrayParameterType> $types
     *
     * @return Generator<JobExecution>
     */
    private function queryList(string $query, array $parameters, array $types): Generator
    {
        $statement = $this->connection->executeQuery($query, $parameters, $types);

        while ($row = $statement->fetchAssociative()) {
            /** @var RowData $row */
            yield $this->fromRow($row);
        }

        $statement->free();
    }

    /**
     * @return array<string, mixed>
     */
    private function toRow(JobExecution $jobExecution): array
    {
        return $this->getNormalizer()->toRow($jobExecution);
    }

    /**
     * @param RowData $row
     */
    private function fromRow(array $row): JobExecution
    {
        return $this->getNormalizer()->fromRow($row);
    }

    private function getNormalizer(): JobExecutionRowNormalizer
    {
        $this->normalizer ??= new JobExecutionRowNormalizer(
            $this->connection->getDatabasePlatform(),
            $this->loggerFactory,
        );

        return $this->normalizer;
    }

    /**
     * Build the query selecting the given columns of the executions matching the query, sorted and limited.
     *
     * @return array{
     *     string,
     *     array<string, mixed>,
     *     array<string, string|ArrayParameterType>,
     * }
     */
    private function buildListQuery(Query $query, string ...$columns): array
    {
        $qb = $this->connection->createQueryBuilder();
        $qb->select(...$columns)
            ->from($this->table);

        [$queryParameters, $queryTypes] = $this->addWheres($query, $qb);

        match ($query->sort()) {
            SortDirection::StartAsc  => $qb->orderBy('start_time', 'asc'),
            SortDirection::StartDesc => $qb->orderBy('start_time', 'desc'),
            SortDirection::EndAsc    => $qb->orderBy('end_time', 'asc'),
            SortDirection::EndDesc   => $qb->orderBy('end_time', 'desc'),
            default => null,
        };
        if ($query->sort() !== null) {
            // Executions with the same date are in a stable order, so that the pages neither repeat nor skip one
            $qb->addOrderBy('id', 'asc');
        }

        $qb->setMaxResults($query->limit());
        $qb->setFirstResult($query->offset());

        return [$qb->getSQL(), $queryParameters, $queryTypes];
    }

    /**
     * @return array{
     *     array<string, mixed>,
     *     array<string, string|ArrayParameterType>,
     * }
     */
    private function addWheres(Query $query, QueryBuilder $qb): array
    {
        $queryParameters = [];
        $queryTypes = [];

        $names = $query->jobs();
        if ($names !== []) {
            $qb->andWhere($qb->expr()->in('job_name', ':jobNames'));
            $queryParameters['jobNames'] = $names;
            $queryTypes['jobNames'] = ArrayParameterType::STRING;
        }

        $ids = $query->ids();
        if ($ids !== []) {
            $qb->andWhere($qb->expr()->in('id', ':ids'));
            $queryParameters['ids'] = $ids;
            $queryTypes['ids'] = ArrayParameterType::STRING;
        }

        $statuses = $query->statuses();
        if ($statuses !== []) {
            $qb->andWhere($qb->expr()->in('status', ':statuses'));
            $queryParameters['statuses'] = \array_map(fn(BatchStatus $s) => $s->value, $statuses);
            $queryTypes['statuses'] = ArrayParameterType::INTEGER;
        }

        if ($query->startTime() !== null) {
            $qb->andWhere($qb->expr()->isNotNull('start_time'));
        }
        $startDateFrom = $query->startTime()?->getFrom();
        if ($startDateFrom !== null) {
            $qb->andWhere($qb->expr()->gte('start_time', ':startDateFrom'));
            $queryParameters['startDateFrom'] = $startDateFrom;
            $queryTypes['startDateFrom'] = Types::DATETIME_IMMUTABLE;
        }
        $startDateTo = $query->startTime()?->getTo();
        if ($startDateTo !== null) {
            $qb->andWhere($qb->expr()->lte('start_time', ':startDateTo'));
            $queryParameters['startDateTo'] = $startDateTo;
            $queryTypes['startDateTo'] = Types::DATETIME_IMMUTABLE;
        }

        if ($query->endTime() !== null) {
            $qb->andWhere($qb->expr()->isNotNull('end_time'));
        }
        $endDateFrom = $query->endTime()?->getFrom();
        if ($endDateFrom !== null) {
            $qb->andWhere($qb->expr()->gte('end_time', ':endDateFrom'));
            $queryParameters['endDateFrom'] = $endDateFrom;
            $queryTypes['endDateFrom'] = Types::DATETIME_IMMUTABLE;
        }
        $endDateTo = $query->endTime()?->getTo();
        if ($endDateTo !== null) {
            $qb->andWhere($qb->expr()->lte('end_time', ':endDateTo'));
            $queryParameters['endDateTo'] = $endDateTo;
            $queryTypes['endDateTo'] = Types::DATETIME_IMMUTABLE;
        }

        // The last sign of life: the heartbeat, or the start time of an execution that has none
        $heartbeatFrom = $query->heartbeat()?->getFrom();
        if ($heartbeatFrom !== null) {
            $qb->andWhere($qb->expr()->or(
                $qb->expr()->gte('heartbeat_at', ':heartbeatFrom'),
                $qb->expr()->and($qb->expr()->isNull('heartbeat_at'), $qb->expr()->gte('start_time', ':heartbeatFrom')),
            ));
            $queryParameters['heartbeatFrom'] = $heartbeatFrom;
            $queryTypes['heartbeatFrom'] = Types::DATETIME_IMMUTABLE;
        }
        $heartbeatTo = $query->heartbeat()?->getTo();
        if ($heartbeatTo !== null) {
            $qb->andWhere($qb->expr()->or(
                $qb->expr()->lte('heartbeat_at', ':heartbeatTo'),
                $qb->expr()->and($qb->expr()->isNull('heartbeat_at'), $qb->expr()->lte('start_time', ':heartbeatTo')),
            ));
            $queryParameters['heartbeatTo'] = $heartbeatTo;
            $queryTypes['heartbeatTo'] = Types::DATETIME_IMMUTABLE;
        }

        return [$queryParameters, $queryTypes];
    }

    /**
     * @param AbstractAsset<Name> $asset
     */
    private function getAssetName(AbstractAsset $asset): string
    {
        if ($asset instanceof NamedObject) {
            return $asset->getObjectName()->toString();
        }

        // deprecated method, untested in latest versions
        return $asset->getName(); // @codeCoverageIgnore
    }
}
