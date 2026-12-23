<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks\Support;

use RuntimeException;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Reporting\ReportingPolicyInterface;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

final class Run
{
    /**
     * Executes a job as the library launchers do, and fails the benchmark if the job does not complete:
     * a benchmark that measures a failed job measures nothing.
     *
     * @param ReportingPolicyInterface|null $reportingPolicy The default policy of job executions when null.
     */
    public static function job(
        JobInterface $job,
        JobExecutionStorageInterface $storage,
        JobExecutionLoggerFactoryInterface $loggerFactory,
        ReportingPolicyInterface|null $reportingPolicy = null,
    ): void {
        // PHPBench disables the garbage collector while measuring: jobs run with it in real life
        \gc_enable();

        $id = \bin2hex(\random_bytes(8));
        $execution = JobExecution::createRoot(
            $id,
            'benchmark',
            logger: $loggerFactory->create($id),
            reportingPolicy: $reportingPolicy,
        );
        $registry = JobRegistry::fromJobArray(['benchmark' => $job]);
        $executor = new JobExecutor($registry, $storage, null, new SystemClock());
        $executor->execute($execution);

        if ($execution->getStatus() !== BatchStatus::Completed) {
            $failures = [];
            foreach ($execution->getAllFailures() as $failure) {
                $failures[] = $failure->getMessage();
            }

            throw new RuntimeException(\sprintf(
                'The job ended %s: %s',
                $execution->getStatus()->name,
                \implode(' / ', $failures),
            ));
        }
    }
}
