<?php

declare(strict_types=1);

namespace Yokai\Batch\Job;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/**
 * This {@see JobInterface} will execute by triggering child jobs.
 * If a child job fails, following child jobs won't be executed.
 * Its progress is stored by a {@see JobExecutionTicker}: at most once per interval of time between children,
 * and always after the last child.
 */
final class JobWithChildJobs implements JobInterface
{
    public function __construct(
        private readonly JobExecutionTicker $ticker,
        private readonly JobExecutor $jobExecutor,
        /**
         * @var iterable<string>
         */
        private readonly iterable $childJobs,
    ) {
    }

    /**
     * When creating {@see JobWithChildJobs}, you might prefer that child jobs are not available from the outside.
     * You can do it by yourself, but this method will do it for you in one line.
     *
     * @param array<string, JobInterface> $children
     * @param JobExecutionTicker|null $ticker Stores the progress between children,
     *                                        defaults to a ticker with the default interval, on $executionStorage.
     *                                        Give the ticker of your application to apply its intervals,
     *                                        the JobExecutionTicker service with the Symfony bundle.
     */
    public static function withAnonymousChildren(
        array $children,
        JobExecutionStorageInterface $executionStorage,
        ClockInterface $clock,
        EventDispatcherInterface|null $eventDispatcher = null,
        JobExecutionTicker|null $ticker = null,
    ): self {
        return new self(
            $ticker ?? new JobExecutionTicker($executionStorage, $clock),
            new JobExecutor(JobRegistry::fromJobArray($children), $executionStorage, $eventDispatcher, $clock),
            \array_keys($children),
        );
    }

    final public function execute(JobExecution $jobExecution): void
    {
        $logger = $jobExecution->getLogger();
        foreach ($this->childJobs as $jobName) {
            $jobExecution->addChildExecution($childExecution = $jobExecution->createChildExecution($jobName));

            // If the job was marked as unsuccessful, the child will not be executed, and marked as abandoned
            if ($jobExecution->getStatus()->isUnsuccessful()) {
                $childExecution->setStatus(BatchStatus::Abandoned);
                $logger->warning('Child job will not be executed', ['job' => $jobName]);

                continue;
            }

            $logger->debug('Starting child job', ['job' => $jobName]);
            $this->jobExecutor->execute($childExecution);

            // Check if the child executed successfully, replicate the status to the job otherwise
            if ($childExecution->getStatus()->isUnsuccessful()) {
                $jobExecution->setStatus($childExecution->getStatus());
                $logger->error('Child job did not executed successfully', ['job' => $jobName]);
            } else {
                $logger->info('Child job executed successfully', ['job' => $jobName]);
            }

            $this->ticker->tick($jobExecution);
        }

        $this->ticker->tick($jobExecution, force: true);
    }
}
