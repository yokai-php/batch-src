<?php

declare(strict_types=1);

namespace Yokai\Batch\Job;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\DefaultTimezone;
use Yokai\Batch\Event\ExceptionEvent;
use Yokai\Batch\Event\PostExecuteEvent;
use Yokai\Batch\Event\PreExecuteEvent;
use Yokai\Batch\Exception\JobExecutionStoppedException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

/**
 * This class is responsible for every job's execution.
 *
 * It contains convenient wrapper around actual execution, for instance
 * - status check to avoid executing something that is not executable
 * - exception handling during execution
 * - stop on request, when the job throws a {@see JobExecutionStoppedException},
 *   or before the job starts, when a stop of the root execution was requested while it was pending
 * - lifecycle events during execution
 * - JobExecution storage before and after execution
 */
final readonly class JobExecutor
{
    public function __construct(
        private JobRegistry $jobRegistry,
        private JobExecutionStorageInterface $jobExecutionStorage,
        private EventDispatcherInterface|null $eventDispatcher,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Execute job and respect rules around it.
     */
    public function execute(JobExecution $jobExecution): void
    {
        $logger = $jobExecution->getLogger();
        $rootExecution = $jobExecution->getRootExecution();
        $name = $jobExecution->getJobName();

        if (!$jobExecution->getStatus()->isExecutable()) {
            $logger->warning('Job execution not allowed to be executed', ['job' => $name]);

            return;
        }

        $logger->debug('Starting job', ['job' => $name]);

        // Considering async execution monitoring,
        // JobExecution needs to be stored before job is actually executed,
        // right after setting start time and status.
        $jobExecution->setStartTime($startTime = DefaultTimezone::now($this->clock));
        $jobExecution->setStatus(BatchStatus::Running);
        $this->jobExecutionStorage->store($rootExecution);

        $this->eventDispatcher?->dispatch(new PreExecuteEvent($jobExecution));

        $status = BatchStatus::Completed;
        $stopped = false;

        try {
            if ($this->isStopRequested($jobExecution)) {
                // Stopped while a worker was starting it: the execution stored above may have replaced the stopped one
                throw new JobExecutionStoppedException($jobExecution);
            }

            $this->jobRegistry->get($name)->execute($jobExecution);
        } catch (JobExecutionStoppedException) {
            // The job stopped at a safe point, on request: not a failure
            $status = BatchStatus::Stopped;
            $stopped = true;
        } catch (Throwable $exception) {
            $event = new ExceptionEvent($jobExecution, $exception);
            $this->eventDispatcher?->dispatch($event);
            $status = $event->getStatus();
            $jobExecution->addFailureException($exception);
        }

        $jobExecution->setEndTime($endTime = DefaultTimezone::now($this->clock));
        $jobExecution->setStatus($status);

        $duration = $startTime->diff($endTime)->format('%Hh %Im %Ss');
        if ($jobExecution->getStatus()->isSuccessful()) {
            $logger->info('Job executed successfully', ['job' => $name, 'duration' => $duration]);
        } elseif ($stopped) {
            $logger->info('Job stopped on request', ['job' => $name, 'duration' => $duration]);
        } else {
            $logger->error('Job did not executed successfully', ['job' => $name, 'duration' => $duration]);
        }

        $summary = $jobExecution->getSummary()->all();
        if ($summary !== []) {
            $logger->debug('Job produced summary', \array_merge(['job' => $name], $summary));
        }

        $this->jobExecutionStorage->store($rootExecution);

        $this->eventDispatcher?->dispatch(new PostExecuteEvent($jobExecution));
    }

    /**
     * Whether a stop of this root execution was requested, before its job starts.
     * A child execution is not checked: its parent job checks the request before each child.
     */
    private function isStopRequested(JobExecution $jobExecution): bool
    {
        return $jobExecution->getParentExecution() === null
            && $this->jobExecutionStorage instanceof StoppableJobExecutionStorageInterface
            && $this->jobExecutionStorage->isStopRequested($jobExecution->getJobName(), $jobExecution->getId());
    }
}
