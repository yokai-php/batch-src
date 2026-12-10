<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks;

use PhpBench\Attributes as Bench;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\FilterUniqueProcessor;
use Yokai\Batch\Job\Item\Writer\NullWriter;
use Yokai\Batch\Sources\Benchmarks\Support\ProductRows;
use Yokai\Batch\Sources\Benchmarks\Support\Run;
use Yokai\Batch\Storage\NullJobExecutionStorage;

/**
 * Deduplicates rows on their SKU, every SKU being unique: the worst case, which is also the common one.
 *
 * mem_peak: the values the processor remembers while the job runs.
 * mem_final: the values it still remembers once the job is over.
 */
#[Bench\Groups(['item-job'])]
#[Bench\Revs(1)]
#[Bench\Iterations(3)]
#[Bench\OutputTimeUnit('seconds', 2)]
final class FilterUniqueProcessorBench
{
    /**
     * Kept after the job, as services are kept in a long-running process.
     */
    private ItemJob $job;

    /**
     * @return iterable<string, array{items: int}>
     */
    public function provideItems(): iterable
    {
        yield '250k' => ['items' => 250_000];
        yield '500k' => ['items' => 500_000];
    }

    /**
     * @param array{items: int} $params
     */
    #[Bench\ParamProviders(['provideItems'])]
    public function benchUniqueSkus(array $params): void
    {
        $storage = new NullJobExecutionStorage();
        $this->job = new ItemJob(
            100,
            new ProductRows($params['items']),
            FilterUniqueProcessor::withArrayKey('sku'),
            new NullWriter(),
            $storage,
        );

        Run::job($this->job, $storage, new NullJobExecutionLoggerFactory());
    }
}
