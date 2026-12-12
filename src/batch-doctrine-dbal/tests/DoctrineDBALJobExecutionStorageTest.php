<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Doctrine\DBAL;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\DBAL\Schema\Sequence;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Throwable;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\CannotDeleteLogsException;
use Yokai\Batch\Exception\CannotRemoveJobExecutionException;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\Exception\RuntimeException as BatchRuntimeException;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\TieredWarningPolicy;
use Yokai\Batch\Storage\JobExecutionOverview;
use Yokai\Batch\Storage\Query;
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\Storage\SortDirection;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Factory\SequenceJobExecutionIdGenerator;
use Yokai\Batch\Test\Storage\JobExecutionStorageTestTrait;
use Yokai\Batch\Tests\Bridge\Doctrine\DBAL\Dummy\SingleConnectionRegistry;
use Yokai\Batch\Warning;

final class DoctrineDBALJobExecutionStorageTest extends DoctrineDBALTestCase
{
    use JobExecutionStorageTestTrait;

    private function createStorage(
        array $options = [],
        JobExecutionLoggerFactoryInterface|null $loggerFactory = null,
    ): DoctrineDBALJobExecutionStorage {
        return new DoctrineDBALJobExecutionStorage(
            $this->doctrine,
            $loggerFactory ?? new InMemoryJobExecutionLoggerFactory(new SystemClock()),
            $options,
        );
    }

    /**
     * A root job execution, which logs reference is given.
     */
    private static function createRootWithLogs(string $id, string $jobName, string $logsReference): JobExecution
    {
        $logger = new InMemoryJobExecutionLogger(new SystemClock(), $logsReference);

        return JobExecution::createRoot($id, $jobName, $logger);
    }

    /**
     * A logger factory that records the logs it is asked to delete, and fails for the references given.
     */
    private static function createLogsDeletionSpy(string ...$undeletable): JobExecutionLoggerFactoryInterface
    {
        return new class($undeletable) implements JobExecutionLoggerFactoryInterface {
            /**
             * @var list<string>
             */
            public array $deleted = [];

            /**
             * Called after each deletion, with the logs reference.
             */
            public \Closure|null $afterDelete = null;

            /**
             * @param list<string> $undeletable
             */
            public function __construct(
                private readonly array $undeletable,
            ) {
            }

            public function create(string $jobExecutionId): InMemoryJobExecutionLogger
            {
                return new InMemoryJobExecutionLogger(new SystemClock());
            }

            public function restore(string $logsReference): InMemoryJobExecutionLogger
            {
                return new InMemoryJobExecutionLogger(new SystemClock(), $logsReference);
            }

            public function delete(string $logsReference): void
            {
                if (\in_array($logsReference, $this->undeletable, true)) {
                    throw new CannotDeleteLogsException($logsReference);
                }

                $this->deleted[] = $logsReference;
                if ($this->afterDelete !== null) {
                    ($this->afterDelete)($logsReference);
                }
            }
        };
    }

    /**
     * Use a connection which records every SQL query it executes, and return the record.
     */
    private function recordQueries(): \ArrayObject
    {
        $queries = new \ArrayObject();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new LoggingMiddleware(new class($queries) extends AbstractLogger {
            public function __construct(
                private readonly \ArrayObject $queries,
            ) {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->queries->append($context['sql']);
                }
            }
        })]);
        $this->connection = DriverManager::getConnection(
            (new DsnParser())->parse(\getenv('DATABASE_URL')),
            $configuration,
        );
        $this->doctrine = new SingleConnectionRegistry($this->connection);

        return $queries;
    }

    public function testCreateStandardTable(): void
    {
        $schemaManager = $this->connection->createSchemaManager();

        self::assertFalse($schemaManager->tablesExist(['yokai_batch_job_execution']));
        $this->createStorage()->setup();
        self::assertTrue($schemaManager->tablesExist(['yokai_batch_job_execution']));

        $columns = $schemaManager->listTableColumns('yokai_batch_job_execution');
        self::assertSame(
            [
                'id',
                'job_name',
                'status',
                'parameters',
                'start_time',
                'end_time',
                'launched_at',
                'stop_requested_at',
                'heartbeat_at',
                'summary',
                'failures',
                'warnings',
                'child_executions',
                'logs',
            ],
            \array_keys($columns),
        );
    }

    public function testCreateCustomTable(): void
    {
        $schemaManager = $this->connection->createSchemaManager();

        self::assertFalse($schemaManager->tablesExist(['acme_job_executions']));
        $this->createStorage(['table' => 'acme_job_executions'])->setup();
        self::assertTrue($schemaManager->tablesExist(['acme_job_executions']));

        $columns = $schemaManager->listTableColumns('acme_job_executions');
        self::assertSame(
            [
                'id',
                'job_name',
                'status',
                'parameters',
                'start_time',
                'end_time',
                'launched_at',
                'stop_requested_at',
                'heartbeat_at',
                'summary',
                'failures',
                'warnings',
                'child_executions',
                'logs',
            ],
            \array_keys($columns),
        );
    }

    public function testSetupPreserveOtherTables(): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $table = new Table('user');
        $table->addColumn('username', Types::STRING);
        $schemaManager->createTable($table);

        self::assertTrue($schemaManager->tablesExist(['user']));
        self::assertFalse($schemaManager->tablesExist(['yokai_batch_job_execution']));
        $this->createStorage()->setup();
        self::assertTrue($schemaManager->tablesExist(['user']));
        self::assertTrue($schemaManager->tablesExist(['yokai_batch_job_execution']));
    }

    public function testSetupSchemaAssetsFilter(): void
    {
        $configuration = new class extends Configuration {
            /**
             * @var list<callable>
             */
            public array $filters = [];

            public function setSchemaAssetsFilter(callable $schemaAssetsFilter): void
            {
                $this->filters[] = $schemaAssetsFilter;
                parent::setSchemaAssetsFilter($schemaAssetsFilter);
            }
        };
        $this->connection = DriverManager::getConnection(
            (new DsnParser())->parse(\getenv('DATABASE_URL')),
            $configuration,
        );
        $this->doctrine = new SingleConnectionRegistry($this->connection);

        $this->createStorage()->setup();

        // the filter used during setup, the original filter is restored afterward
        self::assertCount(2, $configuration->filters);
        $filter = $configuration->filters[0];
        self::assertTrue($filter('yokai_batch_job_execution'));
        self::assertFalse($filter('user'));
        // SQLite has no sequence, but some platforms (PostgreSQL, Oracle) call the filter with sequence objects
        self::assertTrue($filter(new Sequence('yokai_batch_job_execution')));
        self::assertFalse($filter(new Sequence('user_id_seq')));
    }

    public function testStoreInsert(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        $export = JobExecution::createRoot('123', 'export', new NullJobExecutionLogger(), BatchStatus::Running);
        $export->setStartTime(new DateTimeImmutable('2021-09-23 11:05:00'));
        $export->setLaunchedAt(new DateTimeImmutable('2021-09-23 11:04:55'));
        $export->addChildExecution($extract = JobExecution::createChild($export, 'extract'));
        $extract->setStartTime(new DateTimeImmutable('2021-09-23 11:05:01'));
        $export->addChildExecution($upload = JobExecution::createChild($export, 'upload'));
        $extract->addWarning(new Warning('Test warning'));
        $upload->addFailureException(new RuntimeException('Test failure'));
        $storage->store($export);

        $retrievedExport = $storage->retrieve('export', '123');
        self::assertSame('export', $retrievedExport->getJobName());
        self::assertSame('123', $retrievedExport->getId());
        self::assertSame('2021-09-23 11:05:00', $retrievedExport->getStartTime()->format('Y-m-d H:i:s'));
        self::assertNull($retrievedExport->getEndTime());
        self::assertSame('2021-09-23 11:04:55', $retrievedExport->getLaunchedAt()->format('Y-m-d H:i:s'));
        self::assertSame(BatchStatus::Running, $retrievedExport->getStatus());
        $retrievedExtract = $retrievedExport->getChildExecution('extract');
        self::assertNotNull($retrievedExtract);
        self::assertSame('2021-09-23 11:05:01', $retrievedExtract->getStartTime()->format('Y-m-d H:i:s'));
        self::assertNull($retrievedExtract->getEndTime());
        self::assertCount(1, $retrievedExtract->getWarnings());
        self::assertSame('Test warning', $retrievedExtract->getWarnings()[0]->getMessage());
        self::assertSame(1, $retrievedExtract->countWarnings());
        self::assertSame(1, $retrievedExport->countAllWarnings());
        self::assertCount(0, $retrievedExtract->getFailures());
        $retrievedUpload = $retrievedExport->getChildExecution('upload');
        self::assertNotNull($retrievedUpload);
        self::assertNull($retrievedUpload->getStartTime());
        self::assertNull($retrievedUpload->getEndTime());
        self::assertCount(0, $retrievedUpload->getWarnings());
        self::assertCount(1, $retrievedUpload->getFailures());
        self::assertSame('Test failure', $retrievedUpload->getFailures()[0]->getMessage());
    }

    public function testStoreWarningsThatWereOnlyCounted(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        $export = JobExecution::createRoot(
            '123',
            'export',
            new NullJobExecutionLogger(),
            warningPolicy: new TieredWarningPolicy([1 => Detail::Full], []),
        );
        $export->addChildExecution($extract = JobExecution::createChild($export, 'extract'));
        $extract->addWarning(new Warning('Kept', [], ['itemIndex' => 'SKU-001', 'row' => ['a', 'b']]));
        $extract->addWarning(new Warning('Counted'));
        $storage->store($export);

        $retrievedExtract = $storage->retrieve('export', '123')->getChildExecution('extract');
        self::assertNotNull($retrievedExtract);
        self::assertSame(2, $retrievedExtract->countWarnings());
        self::assertEquals($extract->getWarnings(), $retrievedExtract->getWarnings());
        self::assertSame('SKU-001', $retrievedExtract->getWarnings()[0]->getItemIndex());
    }

    public function testStoreDatesOfAClockInAnotherTimezone(): void
    {
        $timezone = \date_default_timezone_get();
        \date_default_timezone_set('Europe/Paris');

        try {
            $storage = $this->createStorage();
            $storage->setup();
            $clock = new FrozenClock(new DateTimeImmutable('2026-12-12 10:00:00', new DateTimeZone('UTC')));
            $factory = new JobExecutionFactory(
                new SequenceJobExecutionIdGenerator(['123']),
                new NullJobExecutionParametersBuilder(),
                new NullJobExecutionLoggerFactory(),
                $clock,
            );
            $executor = new JobExecutor(
                JobRegistry::fromJobArray(['export' => new class implements JobInterface {
                    public function execute(JobExecution $jobExecution): void
                    {
                    }
                }]),
                $storage,
                null,
                $clock,
            );

            $executor->execute($factory->create('export'));

            $retrieved = $storage->retrieve('export', '123');
            self::assertSame($clock->now()->getTimestamp(), $retrieved->getLaunchedAt()?->getTimestamp());
            self::assertSame($clock->now()->getTimestamp(), $retrieved->getStartTime()?->getTimestamp());
            self::assertSame($clock->now()->getTimestamp(), $retrieved->getEndTime()?->getTimestamp());
        } finally {
            \date_default_timezone_set($timezone);
        }
    }

    public function testStoreUpdate(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $storage->store($execution = JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));
        $execution->setStatus(BatchStatus::Completed);
        $storage->store($execution);

        $retrievedExecution = $storage->retrieve('export', '123');
        self::assertSame('export', $retrievedExecution->getJobName());
        self::assertSame('123', $retrievedExecution->getId());
        self::assertSame(BatchStatus::Completed, $retrievedExecution->getStatus());
    }

    public function testStoreFailing(): void
    {
        $this->expectException(CannotStoreJobExecutionException::class);

        $storage = $this->createStorage();
        /** not calling {@see DoctrineDBALJobExecutionStorage::setup} will cause table to not exists */
        $storage->store(JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));
    }

    public function testStopRequests(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        self::assertStopRequests($storage, new DateTimeImmutable('2026-12-12 10:00:00'));
    }

    public function testEndedExecutionsAreNotReopened(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        self::assertEndedExecutionsAreNotReopened($storage);
    }

    public function testStoresIfRunning(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        self::assertStoresIfRunning($storage, new DateTimeImmutable('2026-12-12 10:00:00'));
    }

    public function testStoreIfRunningFailing(): void
    {
        $this->expectException(CannotStoreJobExecutionException::class);

        /** not calling {@see DoctrineDBALJobExecutionStorage::setup} will cause table to not exists */
        $this->createStorage()->storeIfRunning(
            JobExecution::createRoot('123', 'export', new NullJobExecutionLogger(), BatchStatus::Failed),
        );
    }

    public function testSortsSameDatesById(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        self::assertSortsSameDatesById($storage, new DateTimeImmutable('2026-12-12 10:00:00'));
    }

    public function testQueriesByHeartbeat(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        self::assertQueriesByHeartbeat($storage, new DateTimeImmutable('2026-12-12 10:00:00'));
    }

    public function testFailsAJobExecutionWhoseProcessIsSilentAndKeepsItFailed(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $clock = new FrozenClock(new DateTimeImmutable('2026-12-12 10:00:00'));

        // The process stores the progress of its job, then is silent for 2 hours
        $execution = JobExecution::createRoot('123', 'import', new NullJobExecutionLogger(), BatchStatus::Running);
        $execution->setStartTime($clock->now());
        $ticker = new JobExecutionTicker($storage, $clock, 0);
        $ticker->tick($execution);
        $clock->advance('PT2H');

        $detector = JobExecution::createRoot('456', FailStaleJobExecutionsJob::JOB_NAME, new NullJobExecutionLogger());
        (new FailStaleJobExecutionsJob($storage, $clock))->execute($detector);
        self::assertSame(['checked' => 1, 'failed' => 1], $detector->getSummary()->all());

        // The process was alive after all: storing its progress stops it, and what the detector stored is kept
        try {
            $ticker->tick($execution);
            self::fail('The job should have been stopped');
        } catch (JobExecutionAlreadyFinishedException $exception) {
            self::assertSame(BatchStatus::Failed, $exception->getStatus());
        }

        $stored = $storage->retrieve('import', '123');
        self::assertSame(BatchStatus::Failed, $stored->getStatus());
        self::assertSame('2026-12-12 10:00:00', $stored->getHeartbeatAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-12 12:00:00', $stored->getEndTime()?->format('Y-m-d H:i:s'));
        self::assertCount(1, $stored->getFailures());
        self::assertSame(FailStaleJobExecutionsJob::class, $stored->getFailures()[0]->getClass());
    }

    public function testRequestStopWithAMutableDate(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $storage->store(JobExecution::createRoot('123', 'export', new NullJobExecutionLogger(), BatchStatus::Pending));

        self::assertTrue($storage->requestStop('export', '123', new DateTime('2026-12-12 10:00:00')));

        $retrieved = $storage->retrieve('export', '123');
        self::assertSame('2026-12-12 10:00:00', $retrieved->getStopRequestedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-12 10:00:00', $retrieved->getEndTime()?->format('Y-m-d H:i:s'));
    }

    public function testRequestStopFailing(): void
    {
        $this->expectException(CannotStoreJobExecutionException::class);

        $storage = $this->createStorage();
        /** not calling {@see DoctrineDBALJobExecutionStorage::setup} will cause table to not exists */
        $storage->requestStop('export', '123', new DateTimeImmutable());
    }

    public function testIsStopRequestedNotStored(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        self::assertFalse($storage->isStopRequested('export', '123'));
    }

    public function testIsStopRequestedFailing(): void
    {
        $this->expectException(BatchRuntimeException::class);
        $this->expectExceptionMessage('Cannot read the stop request of a job execution. An error occurred.');

        $storage = $this->createStorage();
        /** not calling {@see DoctrineDBALJobExecutionStorage::setup} will cause table to not exists */
        $storage->isStopRequested('export', '123');
    }

    public function testRemove(): void
    {
        $this->expectException(JobExecutionNotFoundException::class);

        $storage = $this->createStorage();
        $storage->setup();
        $storage->store($execution = JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));
        $storage->remove($execution);

        $storage->retrieve('export', '123');
    }

    public function testRemoveDeletesLogs(): void
    {
        $logs = self::createLogsDeletionSpy();
        $storage = $this->createStorage(loggerFactory: $logs);
        $storage->setup();
        $export = self::createRootWithLogs('123', 'export', '123.log');
        $export->addChildExecution(JobExecution::createChild($export, 'extract'));
        $storage->store($export);
        $storage->store(self::createRootWithLogs('456', 'export', '456.log'));

        $storage->remove($export);

        self::assertSame(['123.log'], $logs->deleted);
        self::assertExecutions([['export', '456']], $storage->query((new QueryBuilder())->getQuery()));
    }

    public function testRemoveChildDoesNotDeleteLogsOfTheRoot(): void
    {
        $logs = self::createLogsDeletionSpy();
        $storage = $this->createStorage(loggerFactory: $logs);
        $storage->setup();
        $export = self::createRootWithLogs('123', 'export', '123.log');
        $export->addChildExecution($extract = JobExecution::createChild($export, 'extract'));
        $storage->store($export);

        $storage->remove($extract);

        self::assertSame([], $logs->deleted);
        self::assertExecutions([['export', '123']], $storage->query((new QueryBuilder())->getQuery()));
    }

    public function testRemoveWhenLogsCannotBeDeleted(): void
    {
        $storage = $this->createStorage(loggerFactory: self::createLogsDeletionSpy('123.log'));
        $storage->setup();
        $export = self::createRootWithLogs('123', 'export', '123.log');
        $storage->store($export);

        try {
            $storage->remove($export);
            self::fail('An exception should have been thrown.');
        } catch (CannotRemoveJobExecutionException $exception) {
            self::assertInstanceOf(CannotDeleteLogsException::class, $exception->getPrevious());
        }

        // the job execution stays, so its removal can be tried again
        self::assertExecutions([['export', '123']], $storage->query((new QueryBuilder())->getQuery()));
    }

    public function testRemoveFailing(): void
    {
        $this->expectException(CannotRemoveJobExecutionException::class);

        $storage = $this->createStorage();
        /** not calling {@see DoctrineDBALJobExecutionStorage::setup} will cause table to not exists */
        $storage->remove(JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));
    }

    public function testRetrieve(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $storage->store(JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));
        $storage->store(JobExecution::createRoot('456', 'import', new NullJobExecutionLogger()));

        $execution123 = $storage->retrieve('export', '123');
        self::assertSame('export', $execution123->getJobName());
        self::assertSame('123', $execution123->getId());

        $execution456 = $storage->retrieve('import', '456');
        self::assertSame('import', $execution456->getJobName());
        self::assertSame('456', $execution456->getId());
    }

    public function testRetrieveNotFound(): void
    {
        $this->expectException(JobExecutionNotFoundException::class);

        $storage = $this->createStorage();
        $storage->setup();
        $storage->store(JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));

        $storage->retrieve('export', '456');
    }

    public function testRetrieveFailing(): void
    {
        $this->expectException(JobExecutionNotFoundException::class);

        $storage = $this->createStorage();
        /** not calling {@see DoctrineDBALJobExecutionStorage::setup} will cause table to not exists */
        $storage->retrieve('export', '456');
    }

    #[DataProvider('retrieveInvalid')]
    public function testRetrieveInvalid(array $data, Throwable $error): void
    {
        $this->expectExceptionObject($error);

        $data['id'] = '123';
        $data['job_name'] = 'export';
        $data['status'] ??= BatchStatus::Completed->value;
        $data['parameters'] ??= '[]';
        $data['summary'] ??= '[]';
        $data['failures'] ??= '[]';
        $data['warnings'] ??= '[]';
        $data['child_executions'] ??= '[]';
        $data['logs'] ??= '';

        $storage = $this->createStorage();
        $storage->setup();
        $this->connection->insert('yokai_batch_job_execution', $data);
        $storage->retrieve('export', '123');
    }

    public static function retrieveInvalid(): \Generator
    {
        yield '"parameters" column value is expected to be array' => [
            ['parameters' => '"string"'],
            UnexpectedValueException::type('array', 'string'),
        ];
        yield '"summary" column value is expected to be array' => [
            ['summary' => '"string"'],
            UnexpectedValueException::type('array', 'string'),
        ];
        yield '"failures" column value is expected to be array' => [
            ['failures' => '"string"'],
            UnexpectedValueException::type('array', 'string'),
        ];
        yield '"warnings" column value is expected to be array' => [
            ['warnings' => '"string"'],
            UnexpectedValueException::type('array', 'string'),
        ];
        yield '"child_executions" column value is expected to be array' => [
            ['child_executions' => '"string"'],
            UnexpectedValueException::type('array', 'string'),
        ];
    }

    public function testList(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $this->loadFixtures($storage);

        self::assertExecutionIds(['123'], $storage->list('export'));
        self::assertExecutionIds(['456', '789', '987'], $storage->list('import'));
    }

    #[DataProvider('queries')]
    public function testQuery(QueryBuilder $queryBuilder, array $expectedCouples): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $this->loadFixtures($storage);

        self::assertExecutions($expectedCouples, $storage->query($queryBuilder->getQuery()));
        self::assertCount($storage->count($queryBuilder->getQuery()), $expectedCouples);
    }

    public static function queries(): Generator
    {
        yield 'No filter' => [
            new QueryBuilder(),
            [
                ['export', '123'],
                ['import', '456'],
                ['import', '789'],
                ['import', '987'],
            ],
        ];
        yield 'Filter ids' => [
            (new QueryBuilder())
                ->ids(['123', '987']),
            [
                ['export', '123'],
                ['import', '987'],
            ],
        ];
        yield 'Filter job names' => [
            (new QueryBuilder())
                ->jobs(['export']),
            [
                ['export', '123'],
            ],
        ];
        yield 'Filter statuses' => [
            (new QueryBuilder())
                ->statuses([BatchStatus::Failed]),
            [
                ['import', '456'],
            ],
        ];
        yield 'Order by start ASC' => [
            (new QueryBuilder())
                ->sort(SortDirection::StartAsc),
            [
                ['import', '987'],
                ['import', '789'],
                ['export', '123'],
                ['import', '456'],
            ],
        ];
        yield 'Order by start DESC' => [
            (new QueryBuilder())
                ->sort(SortDirection::StartDesc),
            [
                ['import', '456'],
                ['export', '123'],
                ['import', '789'],
                ['import', '987'],
            ],
        ];
        yield 'Order by end ASC' => [
            (new QueryBuilder())
                ->sort(SortDirection::EndAsc),
            [
                ['import', '789'],
                ['import', '987'],
                ['export', '123'],
                ['import', '456'],
            ],
        ];
        yield 'Order by end DESC' => [
            (new QueryBuilder())
                ->sort(SortDirection::EndDesc),
            [
                ['import', '456'],
                ['export', '123'],
                // Both are not ended: the id decides
                ['import', '789'],
                ['import', '987'],
            ],
        ];
        yield 'Filter start time lower boundary' => [
            (new QueryBuilder())
                ->startTime(new \DateTimeImmutable('2019-07-01T13:00:01+0200'), null),
            [
                ['import', '456'],
            ],
        ];
        yield 'Filter start time upper boundary' => [
            (new QueryBuilder())
                ->startTime(null, new \DateTimeImmutable('2019-06-30T22:00:00+0200')),
            [
                ['import', '789'],
            ],
        ];
        yield 'Filter start time boundaries' => [
            (new QueryBuilder())
                ->startTime(
                    new \DateTimeImmutable('2019-07-01T13:00:01+0200'),
                    new \DateTimeImmutable('2019-07-01T17:29:29+0200'),
                ),
            [
                // none
            ],
        ];
        yield 'Filter end time lower boundary' => [
            (new QueryBuilder())
                ->endTime(new \DateTimeImmutable('2019-07-01T13:30:01+0200'), null),
            [
                ['import', '456'],
            ],
        ];
        yield 'Filter end time upper boundary' => [
            (new QueryBuilder())
                ->endTime(null, new \DateTimeImmutable('2019-07-01T18:29:59+0200')),
            [
                ['export', '123'],
            ],
        ];
        yield 'Filter end time boundaries' => [
            (new QueryBuilder())
                ->endTime(
                    new \DateTimeImmutable('2019-07-01T13:30:01+0200'),
                    new \DateTimeImmutable('2019-07-01T18:29:59+0200'),
                ),
            [],
        ];
    }

    #[DataProvider('queries')]
    public function testOverview(QueryBuilder $queryBuilder, array $expectedCouples): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $this->loadFixtures($storage);

        $overviews = [...$storage->overview($queryBuilder->getQuery())];
        self::assertContainsOnlyInstancesOf(JobExecutionOverview::class, $overviews);
        self::assertExecutions($expectedCouples, $overviews);
    }

    public function testQueryAndOverviewPaginate(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $this->loadFixtures($storage);

        $query = (new QueryBuilder())->sort(SortDirection::StartAsc)->limit(2, 1)->getQuery();
        $expected = [
            ['import', '789'],
            ['export', '123'],
        ];

        self::assertExecutions($expected, $storage->query($query));
        self::assertExecutions($expected, $storage->overview($query));
    }

    public function testOverviewOfCompleteExecution(): void
    {
        $storage = $this->createStorage();
        $storage->setup();

        $export = JobExecution::createRoot(
            '123',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock()),
            BatchStatus::Failed
        );
        $export->setLaunchedAt(new DateTimeImmutable('2021-09-23 11:04:55'));
        $export->setStartTime(new DateTimeImmutable('2021-09-23 11:05:00'));
        $export->setEndTime(new DateTimeImmutable('2021-09-23 11:06:00'));
        $export->addWarning(new Warning('Test warning'));
        $export->addChildExecution($extract = JobExecution::createChild($export, 'extract'));
        $extract->addWarning(new Warning('Test child warning'));
        $export->getLogger()->info('Exported');
        $storage->store($export);

        $overviews = [...$storage->overview((new QueryBuilder())->getQuery())];

        self::assertCount(1, $overviews);
        self::assertSame('123', $overviews[0]->getId());
        self::assertSame('export', $overviews[0]->getJobName());
        self::assertSame(BatchStatus::Failed, $overviews[0]->getStatus());
        self::assertSame('2021-09-23 11:04:55', $overviews[0]->getLaunchedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2021-09-23 11:05:00', $overviews[0]->getStartTime()?->format('Y-m-d H:i:s'));
        self::assertSame('2021-09-23 11:06:00', $overviews[0]->getEndTime()?->format('Y-m-d H:i:s'));

        // the complete execution is still available
        $retrieved = $storage->retrieve('export', '123');
        self::assertCount(1, $retrieved->getWarnings());
        self::assertCount(1, $retrieved->getChildExecution('extract')?->getWarnings() ?? []);
        self::assertStringContainsString('Exported', $retrieved->getLogger()->getReference());
    }

    public function testOverviewWithNullDates(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $storage->store(JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));

        $overviews = [...$storage->overview((new QueryBuilder())->getQuery())];

        self::assertCount(1, $overviews);
        self::assertSame(BatchStatus::Pending, $overviews[0]->getStatus());
        self::assertNull($overviews[0]->getLaunchedAt());
        self::assertNull($overviews[0]->getStartTime());
        self::assertNull($overviews[0]->getEndTime());
    }

    public function testOverviewDoesNotReadHeavyColumns(): void
    {
        $logger = new class extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $queries = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (\is_string($context['sql'] ?? null)) {
                    $this->queries[] = $context['sql'];
                }
            }
        };
        $this->connection = DriverManager::getConnection(
            (new DsnParser())->parse(\getenv('DATABASE_URL')),
            (new Configuration())->setMiddlewares([new LoggingMiddleware($logger)]),
        );
        $this->doctrine = new SingleConnectionRegistry($this->connection);

        $storage = $this->createStorage();
        $storage->setup();

        // these columns would fail to be decoded, if they were read
        $this->connection->insert('yokai_batch_job_execution', [
            'id' => '123',
            'job_name' => 'export',
            'status' => BatchStatus::Completed->value,
            'parameters' => '"string"',
            'summary' => '"string"',
            'failures' => '"string"',
            'warnings' => '"string"',
            'child_executions' => '"string"',
            'logs' => 'not read',
        ]);
        $logger->queries = [];

        self::assertExecutions(
            [['export', '123']],
            $storage->overview((new QueryBuilder())->jobs(['export'])->sort(SortDirection::StartDesc)->getQuery()),
        );

        self::assertCount(1, $logger->queries);
        self::assertStringStartsWith(
            'SELECT id, job_name, status, start_time, end_time, launched_at FROM',
            $logger->queries[0]
        );
        foreach (['*', 'parameters', 'summary', 'failures', 'warnings', 'child_executions', 'logs'] as $column) {
            self::assertStringNotContainsString($column, $logger->queries[0]);
        }
    }

    public function testCountIgnoresLimit(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $this->loadFixtures($storage);

        // Fixtures contain 4 executions in total.
        // With limit(2, 0), query() must return 2 results while count() must return 4.
        $query = (new QueryBuilder())->limit(2, 0)->getQuery();

        $results = [];
        foreach ($storage->query($query) as $execution) {
            $results[] = $execution;
        }
        self::assertCount(2, $results);
        self::assertSame(4, $storage->count($query));
    }

    public function testPurge(): void
    {
        $storage = $this->createStorage();
        $storage->setup();
        $this->loadFixtures($storage);

        // nothing matches: nothing is deleted
        $storage->purge((new QueryBuilder())->jobs(['unknown'])->getQuery());
        self::assertSame(4, $storage->count((new QueryBuilder())->getQuery()));

        // limit is ignored by purge — all "import" executions must be deleted (3 total)
        $storage->purge((new QueryBuilder())->jobs(['import'])->limit(1, 0)->getQuery());

        self::assertExecutions(
            [['export', '123']],
            $storage->query((new QueryBuilder())->getQuery()),
        );
    }

    public function testPurgeDeletesLogs(): void
    {
        $queries = $this->recordQueries();
        $logs = self::createLogsDeletionSpy();
        $storage = $this->createStorage(loggerFactory: $logs);
        $storage->setup();
        $inMemoryLogs = \str_repeat("[2026-12-12 10:00:00] INFO: Imported []\n", 10);
        self::assertGreaterThan(255, \strlen($inMemoryLogs));
        foreach ([['123', 'export'], ['456', 'import'], ['789', 'import']] as [$id, $name]) {
            $execution = self::createRootWithLogs($id, $name, "$id.log");
            $execution->addChildExecution(JobExecution::createChild($execution, 'child'));
            $storage->store($execution);
        }
        $storage->store(self::createRootWithLogs('987', 'import', $inMemoryLogs));
        $queries->exchangeArray([]);

        $storage->purge((new QueryBuilder())->jobs(['import'])->getQuery());

        // one deletion per root job execution, logs contents are not loaded
        $deleted = $logs->deleted;
        \sort($deleted);
        self::assertSame(['456.log', '789.log'], $deleted);
        self::assertExecutions([['export', '123']], $storage->query((new QueryBuilder())->getQuery()));
        // job executions are deleted by their ids, with one query for the batch
        $deletes = \array_values(\array_filter(
            $queries->getArrayCopy(),
            fn(string $sql) => \str_starts_with(\strtoupper($sql), 'DELETE'),
        ));
        self::assertCount(1, $deletes);
        self::assertStringContainsString('id IN (', $deletes[0]);
    }

    public function testPurgeReadsLogsReferencesByBatches(): void
    {
        $queries = $this->recordQueries();
        $logs = self::createLogsDeletionSpy();
        $storage = $this->createStorage(loggerFactory: $logs);
        $storage->setup();
        $expected = [];
        for ($i = 1; $i <= 1001; $i++) {
            $id = \sprintf('%04d', $i);
            $storage->store(self::createRootWithLogs($id, 'import', "$id.log"));
            $expected[] = "$id.log";
        }
        $queries->exchangeArray([]);

        $storage->purge((new QueryBuilder())->getQuery());

        self::assertSame($expected, $logs->deleted);
        self::assertSame(0, $storage->count((new QueryBuilder())->getQuery()));
        $selects = \array_filter(
            $queries->getArrayCopy(),
            fn(string $sql) => \str_starts_with(\strtoupper($sql), 'SELECT'),
        );
        self::assertCount(2 + 1, $selects); // 2 batches of logs references, then the count
        $deletes = \array_filter(
            $queries->getArrayCopy(),
            fn(string $sql) => \str_starts_with(\strtoupper($sql), 'DELETE'),
        );
        self::assertCount(2, $deletes); // the job executions of each batch
    }

    public function testPurgeDoesNotDeleteAnExecutionThatMatchesAfterBeingRead(): void
    {
        $logs = self::createLogsDeletionSpy();
        $storage = $this->createStorage(loggerFactory: $logs);
        $storage->setup();
        $running = self::createRootWithLogs('100', 'import', '100.log');
        $running->setStatus(BatchStatus::Running);
        $storage->store($running);
        foreach (['456', '789'] as $id) {
            $completed = self::createRootWithLogs($id, 'import', "$id.log");
            $completed->setStatus(BatchStatus::Completed);
            $storage->store($completed);
        }
        // the running job execution ends while the logs of the completed ones are deleted
        $logs->afterDelete = function (string $logsReference) use ($storage, $running): void {
            if ($logsReference === '456.log') {
                $running->setStatus(BatchStatus::Completed);
                $storage->store($running);
            }
        };

        $storage->purge((new QueryBuilder())->statuses([BatchStatus::Completed])->getQuery());

        // it now matches the query, but it was not read: neither it nor its logs are deleted
        self::assertSame(['456.log', '789.log'], $logs->deleted);
        self::assertExecutions([['import', '100']], $storage->query((new QueryBuilder())->getQuery()));
        self::assertSame(
            BatchStatus::Completed,
            $storage->retrieve('import', '100')->getStatus(),
        );
    }

    public function testPurgeWhenLogsCannotBeDeleted(): void
    {
        $storage = $this->createStorage(loggerFactory: self::createLogsDeletionSpy('789.log'));
        $storage->setup();
        foreach (['456', '789'] as $id) {
            $storage->store(self::createRootWithLogs($id, 'import', "$id.log"));
        }

        try {
            $storage->purge((new QueryBuilder())->jobs(['import'])->getQuery());
            self::fail('An exception should have been thrown.');
        } catch (CannotDeleteLogsException) {
        }

        // the job executions stay, so the purge can be tried again
        self::assertExecutions(
            [['import', '456'], ['import', '789']],
            $storage->query((new QueryBuilder())->getQuery()),
        );
    }

    public static function assertExecutionIds(array $ids, iterable $executions): void
    {
        $actualIds = [];
        /** @var JobExecution $execution */
        foreach ($executions as $execution) {
            self::assertInstanceOf(JobExecution::class, $execution);
            $actualIds[] = $execution->getId();
        }

        self::assertSame($ids, $actualIds);
    }

    private static function assertExecutions(array $expectedCouples, iterable $executions): void
    {
        $expected = [];
        foreach ($expectedCouples as [$jobName, $executionId]) {
            $expected[] = $jobName . '/' . $executionId;
        }

        $actual = [];
        /** @var JobExecution $execution */
        foreach ($executions as $execution) {
            $actual[] = $execution->getJobName() . '/' . $execution->getId();
        }

        self::assertSame($expected, $actual);
    }

    private function loadFixtures(DoctrineDBALJobExecutionStorage $storage): void
    {
        // completed export started at 2019-07-01 13:00 and ended at 2019-07-01 13:30
        $completedExport = JobExecution::createRoot(
            '123',
            'export',
            new NullJobExecutionLogger(),
            BatchStatus::Completed
        );
        $completedExport->setStartTime(\DateTimeImmutable::createFromFormat(DATE_ISO8601, '2019-07-01T13:00:00+0200'));
        $completedExport->setEndTime(\DateTimeImmutable::createFromFormat(DATE_ISO8601, '2019-07-01T13:30:00+0200'));
        $storage->store($completedExport);

        // failed import started at 2019-07-01 17:30 and ended at 2019-07-01 18:30
        $failedImport = JobExecution::createRoot('456', 'import', new NullJobExecutionLogger(), BatchStatus::Failed);
        $failedImport->setStartTime(\DateTimeImmutable::createFromFormat(DATE_ISO8601, '2019-07-01T17:30:00+0200'));
        $failedImport->setEndTime(\DateTimeImmutable::createFromFormat(DATE_ISO8601, '2019-07-01T18:30:00+0200'));
        $storage->store($failedImport);

        // running import started at 2019-06-30 22:00 and not ended
        $runningImport = JobExecution::createRoot('789', 'import', new NullJobExecutionLogger(), BatchStatus::Running);
        $runningImport->setStartTime(\DateTimeImmutable::createFromFormat(DATE_ISO8601, '2019-06-30T22:00:00+0200'));
        $runningImport->getLogger()->debug('Importing things');
        $runningImport->getLogger()->info('Thing imported');
        $runningImport->getLogger()->warning('Weird thing imported');
        $storage->store($runningImport);

        // pending import not started and not ended
        $pendingImport = JobExecution::createRoot('987', 'import', new NullJobExecutionLogger(), BatchStatus::Pending);
        $storage->store($pendingImport);
    }
}
