<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks;

use PhpBench\Attributes as Bench;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALInsertWriter;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALQueryCursorReader;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALQueryOffsetReader;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Writer\NullWriter;
use Yokai\Batch\Sources\Benchmarks\Support\Doctrine;
use Yokai\Batch\Sources\Benchmarks\Support\ProductRows;
use Yokai\Batch\Sources\Benchmarks\Support\ProductValidator;
use Yokai\Batch\Sources\Benchmarks\Support\Run;
use Yokai\Batch\Sources\Benchmarks\Support\Workspace;
use Yokai\Batch\Storage\NullJobExecutionStorage;
use Yokai\Batch\Storage\QueryBuilder;

/**
 * The doctrine/dbal bridge on a SQLite database file.
 */
#[Bench\Groups(['doctrine-dbal'])]
#[Bench\Revs(1)]
#[Bench\Iterations(3)]
#[Bench\OutputTimeUnit('seconds', 2)]
#[Bench\BeforeClassMethods('seed')]
final class DoctrineDBALBench
{
    private const WORKSPACE = 'doctrine-dbal';
    private const PRODUCTS = 200_000;
    private const STORED_EXECUTIONS = 20;

    public static function seed(): void
    {
        Workspace::remove(self::WORKSPACE);
        $directory = Workspace::path(self::WORKSPACE);

        Doctrine::open($directory . '/products.sqlite')->seedProducts(self::PRODUCTS);

        // One import job with 10% of errors, stored as the bundle stores it by default, then copied:
        // the job executions an application lists in its user interface.
        $doctrine = Doctrine::open($directory . '/executions.sqlite');
        $loggerFactory = new InMemoryJobExecutionLoggerFactory(new SystemClock());
        $storage = new DoctrineDBALJobExecutionStorage($doctrine, $loggerFactory, []);
        $storage->setup();
        $job = new ItemJob(
            100,
            new ProductRows(20_000, 10),
            new ProductValidator(ProductValidator::ON_ERROR),
            new NullWriter(),
            $storage,
        );
        Run::job($job, $storage, $loggerFactory);
        $connection = $doctrine->connection();
        /** @var array<string, mixed> $row */
        $row = $connection->fetchAssociative('SELECT * FROM yokai_batch_job_execution');
        for ($copy = 1; $copy < self::STORED_EXECUTIONS; $copy++) {
            $connection->insert('yokai_batch_job_execution', ['id' => 'copy-' . $copy] + $row);
        }
    }

    /**
     * @return iterable<string, array{rows: int}>
     */
    public function provideRows(): iterable
    {
        yield '100k' => ['rows' => self::PRODUCTS / 2];
        yield '200k' => ['rows' => self::PRODUCTS];
    }

    /**
     * Reads products page by page with LIMIT and OFFSET: each page reads again every row before it.
     *
     * @param array{rows: int} $params
     */
    #[Bench\ParamProviders(['provideRows'])]
    public function benchOffsetReader(array $params): void
    {
        $doctrine = Doctrine::open(Workspace::path(self::WORKSPACE) . '/products.sqlite');
        $this->read(new DoctrineDBALQueryOffsetReader(
            $doctrine,
            'SELECT * FROM product WHERE id <= ' . $params['rows'] . ' ORDER BY id LIMIT {limit} OFFSET {offset}',
        ));
    }

    /**
     * Reads products page by page, each page starting after the last id read.
     *
     * @param array{rows: int} $params
     */
    #[Bench\ParamProviders(['provideRows'])]
    public function benchCursorReader(array $params): void
    {
        $doctrine = Doctrine::open(Workspace::path(self::WORKSPACE) . '/products.sqlite');
        $this->read(new DoctrineDBALQueryCursorReader(
            $doctrine,
            'SELECT * FROM product WHERE id > {after} AND id <= ' . $params['rows'] . ' ORDER BY id LIMIT {limit}',
            'id',
            0,
        ));
    }

    /**
     * Inserts products in a new table, batch by batch.
     *
     * @return iterable<string, array{items: int}>
     */
    public function provideInserts(): iterable
    {
        yield '20k' => ['items' => 20_000];
        yield '40k' => ['items' => 40_000];
    }

    /**
     * @param array{items: int} $params
     */
    #[Bench\ParamProviders(['provideInserts'])]
    public function benchInsertWriter(array $params): void
    {
        $file = Workspace::path(self::WORKSPACE) . '/insert-' . \getmypid() . '.sqlite';
        if (\file_exists($file)) {
            \unlink($file);
        }
        $doctrine = Doctrine::open($file);
        $doctrine->connection()->executeStatement(
            'CREATE TABLE product (sku VARCHAR(255), name VARCHAR(255), email VARCHAR(255), description TEXT)',
        );

        $storage = new NullJobExecutionStorage();
        $job = new ItemJob(
            100,
            new ProductRows($params['items']),
            new NullProcessor(),
            new DoctrineDBALInsertWriter($doctrine, 'product'),
            $storage,
        );
        Run::job($job, $storage, new NullJobExecutionLoggerFactory());
        \unlink($file);
    }

    /**
     * Lists a page of stored job executions, as the user interface does: overviews in an array, for the template.
     */
    public function benchListJobExecutions(): void
    {
        $storage = $this->executionStorage();

        $query = (new QueryBuilder())->limit(self::STORED_EXECUTIONS, 0)->getQuery();

        $executions = [];
        foreach ($storage->overview($query) as $execution) {
            $executions[] = $execution;
        }
        \assert(\count($executions) === self::STORED_EXECUTIONS);
    }

    /**
     * Lists the same page of complete job executions, with their warnings and logs, in an array.
     */
    public function benchListJobExecutionsInFull(): void
    {
        $storage = $this->executionStorage();

        $query = (new QueryBuilder())->limit(self::STORED_EXECUTIONS, 0)->getQuery();

        $executions = [];
        foreach ($storage->query($query) as $execution) {
            $executions[] = $execution;
        }
        \assert(\count($executions) === self::STORED_EXECUTIONS);
    }

    private function executionStorage(): DoctrineDBALJobExecutionStorage
    {
        \gc_enable();

        return new DoctrineDBALJobExecutionStorage(
            Doctrine::open(Workspace::path(self::WORKSPACE) . '/executions.sqlite'),
            new InMemoryJobExecutionLoggerFactory(new SystemClock()),
            [],
        );
    }

    private function read(DoctrineDBALQueryOffsetReader|DoctrineDBALQueryCursorReader $reader): void
    {
        $storage = new NullJobExecutionStorage();
        Run::job(
            new ItemJob(500, $reader, new NullProcessor(), new NullWriter(), $storage),
            $storage,
            new NullJobExecutionLoggerFactory(),
        );
    }
}
