<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Integration;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Yokai\Batch\Bridge\League\Flysystem\Job\CopyFilesJob;
use Yokai\Batch\Bridge\League\Flysystem\Job\DeleteFilesJob;
use Yokai\Batch\Bridge\League\Flysystem\Job\MoveFilesJob;
use Yokai\Batch\Bridge\League\Flysystem\Job\Parameters\ListFilesParameterAccessor;
use Yokai\Batch\Bridge\OpenSpout\Reader\FlatFileReader;
use Yokai\Batch\Bridge\OpenSpout\Reader\HeaderStrategy;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Reader\ParameterAccessorReader;
use Yokai\Batch\Job\Item\Writer\CallbackWriter;
use Yokai\Batch\Job\Item\Writer\LaunchJobForEachItemWriter;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\Job\Parameters\JobExecutionParameterAccessor;
use Yokai\Batch\Job\Parameters\ReplaceWithVariablesParameterAccessor;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Launcher\SimpleJobLauncher;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/**
 * Import every CSV file a partner drops in the inbox of a remote filesystem:
 * - claim: move the files from the remote inbox to a remote directory dedicated to this execution,
 *   so that files arriving during the import are left for the next execution
 * - download: copy the files to the local filesystem, where file readers can open them
 * - import: launch an import job for each local file
 * - archive: move the files from the remote directory of the execution to the remote archive
 * - cleanup: delete the local files
 */
final class ImportOrdersFromRemoteCsvTest extends JobTestCase
{
    private const LOCAL_DIR = self::OUTPUT_DIR . '/import-orders-from-remote-csv';

    private Filesystem $remote;

    private Filesystem $local;

    /**
     * @var list<array<string, string>>
     */
    private array $imported = [];

    protected function setUp(): void
    {
        $this->remote = new Filesystem(new InMemoryFilesystemAdapter());
        $this->remote->write('inbox/orders-1.csv', "reference,amount\nORD-1,10\nORD-2,20\n");
        $this->remote->write('inbox/orders-2.csv', "reference,amount\nORD-3,30\n");
        $this->remote->write('inbox/readme.txt', 'Not an order file');

        $this->local = new Filesystem(new LocalFilesystemAdapter(self::LOCAL_DIR));
    }

    protected function getJobName(): string
    {
        return 'import-orders-from-remote-csv';
    }

    protected function createJob(JobExecutionStorageInterface $executionStorage): JobInterface
    {
        $executionDir = new ReplaceWithVariablesParameterAccessor(
            new StaticValueParameterAccessor('processing/{id}'),
            new SystemClock(),
        );

        $importFileJob = new ItemJob(
            50,
            new FlatFileReader(
                filePath: new JobExecutionParameterAccessor('file'),
                headerStrategy: HeaderStrategy::combine(),
            ),
            new NullProcessor(),
            new CallbackWriter(function (iterable $orders): void {
                foreach ($orders as $order) {
                    $this->imported[] = $order;
                }
            }),
            self::ticker($executionStorage),
        );

        $launcher = new SimpleJobLauncher(
            new JobExecutionAccessor(
                new JobExecutionFactory(
                    new UniqidJobExecutionIdGenerator(),
                    new NullJobExecutionParametersBuilder(),
                    new InMemoryJobExecutionLoggerFactory(new SystemClock()),
                    new SystemClock(),
                ),
                $executionStorage,
            ),
            self::createJobExecutor($executionStorage, ['import-orders-file' => $importFileJob]),
        );

        return new JobWithChildJobs(
            self::ticker($executionStorage),
            self::createJobExecutor($executionStorage, [
                'claim' => new MoveFilesJob(
                    location: new ListFilesParameterAccessor(
                        filesystem: $this->remote,
                        location: new StaticValueParameterAccessor('inbox'),
                        filter: ListFilesParameterAccessor::withExtension('csv'),
                    ),
                    source: $this->remote,
                    destination: $this->remote,
                    transformLocation: fn(string $path, JobExecution $execution) => \sprintf(
                        'processing/%s/%s',
                        $execution->getId(),
                        \basename($path),
                    ),
                ),
                'download' => new CopyFilesJob(
                    location: new ListFilesParameterAccessor($this->remote, $executionDir),
                    source: $this->remote,
                    destination: $this->local,
                ),
                'import' => new ItemJob(
                    1,
                    new ParameterAccessorReader(new ListFilesParameterAccessor($this->local, $executionDir)),
                    new NullProcessor(),
                    new LaunchJobForEachItemWriter(
                        $launcher,
                        'import-orders-file',
                        fn(string $path) => ['file' => self::LOCAL_DIR . '/' . $path],
                    ),
                    self::ticker($executionStorage),
                ),
                'archive' => new MoveFilesJob(
                    location: new ListFilesParameterAccessor($this->remote, $executionDir),
                    source: $this->remote,
                    destination: $this->remote,
                    transformLocation: fn(string $path) => 'archive/' . \substr($path, \strlen('processing/')),
                ),
                'cleanup' => new DeleteFilesJob(
                    location: new ListFilesParameterAccessor($this->local, $executionDir),
                    filesystem: $this->local,
                ),
            ]),
            ['claim', 'download', 'import', 'archive', 'cleanup'],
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
            [
                ['reference' => 'ORD-1', 'amount' => '10'],
                ['reference' => 'ORD-2', 'amount' => '20'],
                ['reference' => 'ORD-3', 'amount' => '30'],
            ],
            $this->imported,
        );
        self::assertSame(2, $jobExecution->getChildExecution('import')->getSummary()->get('write'));

        $remoteFiles = $this->remote->listContents('', true)
            ->filter(fn($attributes) => $attributes->isFile())
            ->map(fn($attributes) => $attributes->path())
            ->toArray();
        \sort($remoteFiles);
        self::assertSame(
            ["archive/{$id}/orders-1.csv", "archive/{$id}/orders-2.csv", 'inbox/readme.txt'],
            $remoteFiles,
            'Imported files are archived, other files are left in the inbox',
        );

        self::assertSame(
            [],
            $this->local->listContents('', true)->filter(fn($attributes) => $attributes->isFile())->toArray(),
            'Local files are deleted',
        );
    }
}
