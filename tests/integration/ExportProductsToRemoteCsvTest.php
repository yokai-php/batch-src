<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Integration;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Yokai\Batch\Bridge\League\Flysystem\Job\MoveFilesJob;
use Yokai\Batch\Bridge\OpenSpout\Writer\FlatFileWriter;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Reader\StaticIterableReader;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\Job\Parameters\ReplaceWithVariablesParameterAccessor;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/**
 * Export products to a CSV file on a remote filesystem:
 * - export: write the file on the local filesystem, where file writers can open it
 * - upload: move the file from the local filesystem to the outbox of the remote filesystem
 */
final class ExportProductsToRemoteCsvTest extends JobTestCase
{
    private const LOCAL_DIR = self::OUTPUT_DIR . '/export-products-to-remote-csv';

    private Filesystem $remote;

    private Filesystem $local;

    protected function setUp(): void
    {
        $this->remote = new Filesystem(new InMemoryFilesystemAdapter());
        $this->local = new Filesystem(new LocalFilesystemAdapter(self::LOCAL_DIR));
    }

    protected function getJobName(): string
    {
        return 'export-products-to-remote-csv';
    }

    protected function createJob(JobExecutionStorageInterface $executionStorage): JobInterface
    {
        return new JobWithChildJobs(
            self::ticker($executionStorage),
            self::createJobExecutor($executionStorage, [
                'export' => new ItemJob(
                    50,
                    new StaticIterableReader([
                        ['sku' => 'SKU-1', 'price' => 10],
                        ['sku' => 'SKU-2', 'price' => 20],
                    ]),
                    new NullProcessor(),
                    new FlatFileWriter(
                        filePath: new ReplaceWithVariablesParameterAccessor(
                            new StaticValueParameterAccessor(self::LOCAL_DIR . '/{id}/products.csv'),
                            new SystemClock(),
                        ),
                        headers: ['sku', 'price'],
                    ),
                    self::ticker($executionStorage),
                ),
                'upload' => new MoveFilesJob(
                    location: new ReplaceWithVariablesParameterAccessor(
                        new StaticValueParameterAccessor('{id}/products.csv'),
                        new SystemClock(),
                    ),
                    source: $this->local,
                    destination: $this->remote,
                    transformLocation: fn(string $path, JobExecution $execution) => \sprintf(
                        'outbox/products-%s.csv',
                        $execution->getId(),
                    ),
                ),
            ]),
            ['export', 'upload'],
        );
    }

    protected function assertAgainstExecution(
        JobExecutionStorageInterface $jobExecutionStorage,
        JobExecution $jobExecution,
    ): void {
        parent::assertAgainstExecution($jobExecutionStorage, $jobExecution);

        self::assertFalse($jobExecution->getStatus()->isUnsuccessful());

        $id = $jobExecution->getId();
        self::assertSame(
            "\u{FEFF}sku,price\nSKU-1,10\nSKU-2,20\n",
            $this->remote->read("outbox/products-{$id}.csv"),
            'Exported file is on the remote filesystem',
        );
        self::assertFalse($this->local->has("{$id}/products.csv"), 'Local file is deleted');
    }
}
