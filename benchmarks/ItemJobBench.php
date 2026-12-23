<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks;

use PhpBench\Attributes as Bench;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage;
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Writer\NullWriter;
use Yokai\Batch\Reporting\ReportingPolicyInterface;
use Yokai\Batch\Reporting\TieredReportingPolicy;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Sources\Benchmarks\Support\Doctrine;
use Yokai\Batch\Sources\Benchmarks\Support\ProductRows;
use Yokai\Batch\Sources\Benchmarks\Support\ProductValidator;
use Yokai\Batch\Sources\Benchmarks\Support\Run;
use Yokai\Batch\Sources\Benchmarks\Support\Workspace;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/**
 * An import job that skips one item in ten, run as the Symfony bundle runs it by default:
 * logs kept in memory, warnings bounded by the default policy, job execution stored after each batch.
 *
 * mem_peak: what the job execution accumulates (logs, warnings up to the thresholds of the policy)
 * and its serialized copy.
 * mem_final: what is still referenced once the job is over, as in a Messenger worker.
 * time: the cost of storing the whole job execution after each batch, which grows with it.
 *
 * Both sizes skip more items than the default policy keeps warnings (1,000): from one to the other,
 * only the "unbounded" case keeps more warnings.
 */
#[Bench\Groups(['item-job'])]
#[Bench\Revs(1)]
#[Bench\Iterations(3)]
#[Bench\OutputTimeUnit('seconds', 2)]
#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
final class ItemJobBench
{
    private string $workspace;
    private JobExecutionLoggerFactoryInterface $loggerFactory;
    private JobExecutionStorageInterface $storage;
    private ReportingPolicyInterface $reportingPolicy;
    /**
     * Kept after the job, as services are kept in a long-running process.
     */
    private ItemJob $job;

    /**
     * @return iterable<string, array{skip: string|null, logs: string, storage: string, warnings?: string}>
     */
    public function provideCases(): iterable
    {
        yield 'valid items' => ['skip' => null, 'logs' => 'memory', 'storage' => 'filesystem'];
        yield 'skipped' => ['skip' => ProductValidator::JUST_SKIP, 'logs' => 'memory', 'storage' => 'filesystem'];
        yield 'errors' => ['skip' => ProductValidator::ON_ERROR, 'logs' => 'memory', 'storage' => 'filesystem'];
        yield 'errors, stream logs' => ['skip' => ProductValidator::ON_ERROR, 'logs' => 'stream', 'storage' => 'filesystem'];
        yield 'errors, dbal storage' => ['skip' => ProductValidator::ON_ERROR, 'logs' => 'memory', 'storage' => 'dbal'];
        yield 'errors, unbounded' => [
            'skip' => ProductValidator::ON_ERROR,
            'logs' => 'memory',
            'storage' => 'filesystem',
            'warnings' => 'unbounded',
        ];
    }

    /**
     * Two sizes: when the second costs more than twice the first, the cost is not linear.
     *
     * @return iterable<string, array{items: int}>
     */
    public function provideItems(): iterable
    {
        yield '20k' => ['items' => 20_000];
        yield '40k' => ['items' => 40_000];
    }

    /**
     * @param array{skip: string|null, logs: string, storage: string, warnings?: string, items: int} $params
     */
    public function setUp(array $params): void
    {
        $this->workspace = 'item-job-' . \getmypid();
        $directory = Workspace::path($this->workspace);

        $this->loggerFactory = match ($params['logs']) {
            'stream' => new StreamJobExecutionLoggerFactory($directory . '/logs', new SystemClock()),
            default => new InMemoryJobExecutionLoggerFactory(new SystemClock()),
        };
        if ($params['storage'] === 'dbal') {
            $storage = new DoctrineDBALJobExecutionStorage(
                Doctrine::open($directory . '/storage.sqlite'),
                $this->loggerFactory,
                [],
            );
            $storage->setup();
            $this->storage = $storage;
        } else {
            $this->storage = new FilesystemJobExecutionStorage(
                new JsonJobExecutionSerializer($this->loggerFactory),
                $this->loggerFactory,
                $directory . '/storage',
            );
        }

        $this->reportingPolicy = match ($params['warnings'] ?? 'default') {
            'unbounded' => TieredReportingPolicy::unbounded(),
            default => TieredReportingPolicy::default(),
        };

        $this->job = new ItemJob(
            100,
            new ProductRows($params['items'], $params['skip'] === null ? 0 : 10),
            new ProductValidator($params['skip'] ?? ProductValidator::JUST_SKIP),
            new NullWriter(),
            $this->storage,
        );
    }

    public function tearDown(): void
    {
        Workspace::remove($this->workspace);
    }

    #[Bench\ParamProviders(['provideCases', 'provideItems'])]
    public function benchImport(): void
    {
        Run::job($this->job, $this->storage, $this->loggerFactory, $this->reportingPolicy);
    }
}
