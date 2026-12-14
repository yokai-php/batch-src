<?php

declare(strict_types=1);

namespace Yokai\Batch\Job;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\JobExecutionStoppedException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/**
 * This {@see JobInterface} will execute by triggering child jobs.
 * If a child job fails, following child jobs won't be executed.
 * Its progress is stored by a {@see JobExecutionTicker}: at most once per interval of time between children,
 * and always after the last child.
 * Before each child, it checks whether a stop was requested: if so, or if a child was stopped on request,
 * the following children are not executed, and marked as abandoned, and the job stops.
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
        $stopRequested = false;
        foreach ($this->childJobs as $jobName) {
            $jobExecution->addChildExecution($childExecution = $jobExecution->createChildExecution($jobName));

            // Before a child, a safe point to stop: checked each time, whatever the interval of the ticker
            if (!$stopRequested && !$jobExecution->getStatus()->isUnsuccessful()) {
                $stopRequested = $this->ticker->isStopRequested($jobExecution);
            }

            // If the job was stopped or marked as unsuccessful, the child will not be executed, and marked as abandoned
            if ($stopRequested || $jobExecution->getStatus()->isUnsuccessful()) {
                $childExecution->setStatus(BatchStatus::Abandoned);
                $logger->warning('Child job will not be executed', ['job' => $jobName]);

                continue;
            }

            $logger->debug('Starting child job', ['job' => $jobName]);
            $this->jobExecutor->execute($childExecution);

            // Check if the child executed successfully, replicate the status to the job otherwise
            $childStatus = $childExecution->getStatus();
            if ($childStatus->isUnsuccessful()) {
                $jobExecution->setStatus($childStatus);
                // A child stopped on request stops the job, even if it was the last one
                $stopRequested = $childStatus === BatchStatus::Stopped && $this->ticker->isStopRequested($jobExecution);
                if ($stopRequested) {
                    $logger->info('Child job stopped on request', ['job' => $jobName]);
                } else {
                    $logger->error('Child job did not executed successfully', ['job' => $jobName]);
                }
            } else {
                $logger->info('Child job executed successfully', ['job' => $jobName]);
            }

            // The stop request is checked before the next child, not here: after the last child, the job completes
            $this->ticker->tick($jobExecution, stoppable: false);
        }

        $this->ticker->tick($jobExecution, force: true, stoppable: false);

        if ($stopRequested) {
            throw new JobExecutionStoppedException($jobExecution);
        }
    }
}
