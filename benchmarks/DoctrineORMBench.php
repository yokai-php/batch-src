<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks;

use PhpBench\Attributes as Bench;
use Yokai\Batch\Bridge\Doctrine\ORM\EntityReader;
use Yokai\Batch\Bridge\Doctrine\Persistence\ObjectRegistry;
use Yokai\Batch\Bridge\Doctrine\Persistence\ObjectWriter;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Writer\NullWriter;
use Yokai\Batch\Sources\Benchmarks\Support\Doctrine;
use Yokai\Batch\Sources\Benchmarks\Support\Entity\Product;
use Yokai\Batch\Sources\Benchmarks\Support\ProductRows;
use Yokai\Batch\Sources\Benchmarks\Support\ProductUpdater;
use Yokai\Batch\Sources\Benchmarks\Support\Run;
use Yokai\Batch\Sources\Benchmarks\Support\Workspace;
use Yokai\Batch\Storage\NullJobExecutionStorage;

/**
 * The doctrine/orm and doctrine/persistence bridges on a SQLite database file.
 */
#[Bench\Groups(['doctrine-orm'])]
#[Bench\Revs(1)]
#[Bench\Iterations(3)]
#[Bench\OutputTimeUnit('seconds', 2)]
#[Bench\BeforeClassMethods('seed')]
final class DoctrineORMBench
{
    private const WORKSPACE = 'doctrine-orm';
    private const PRODUCTS = 50_000;

    /**
     * Kept after the job, as services are kept in a long-running process.
     */
    private ItemJob $job;

    public static function seed(): void
    {
        Workspace::remove(self::WORKSPACE);
        Doctrine::open(self::database())->seedProducts(self::PRODUCTS);
    }

    /**
     * Reads every product to write it elsewhere (a file, another database…): nothing clears the entity manager.
     */
    public function benchEntityReader(): void
    {
        $storage = new NullJobExecutionStorage();
        $this->job = new ItemJob(
            100,
            new EntityReader(Doctrine::open(self::database()), Product::class),
            new NullProcessor(),
            new NullWriter(),
            $storage,
        );

        Run::job($this->job, $storage, new NullJobExecutionLoggerFactory());
    }

    /**
     * Updates every product from an import file, finding each one with the registry.
     *
     * mem_final: the identities the registry still remembers once the job is over.
     */
    public function benchObjectRegistry(): void
    {
        $doctrine = Doctrine::open(self::database());
        $storage = new NullJobExecutionStorage();
        $this->job = new ItemJob(
            100,
            new ProductRows(self::PRODUCTS),
            new ProductUpdater(new ObjectRegistry($doctrine)),
            new ObjectWriter($doctrine),
            $storage,
        );

        Run::job($this->job, $storage, new NullJobExecutionLoggerFactory());
    }

    private static function database(): string
    {
        return Workspace::path(self::WORKSPACE) . '/products.sqlite';
    }
}
