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
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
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
 * - end without storing, when the storage throws a {@see JobExecutionAlreadyFinishedException}:
 *   the job execution has ended in another process, and what that process stored is kept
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

        try {
            $this->jobExecutionStorage->store($rootExecution);
        } catch (JobExecutionAlreadyFinishedException $exception) {
            // Ended by another process while this one was starting it: stopped while pending, for instance
            $this->endedElsewhere($jobExecution, $exception);

            return;
        }

        $this->eventDispatcher?->dispatch(new PreExecuteEvent($jobExecution));

        $status = BatchStatus::Completed;
        $stopped = false;
        $endedElsewhere = null;

        try {
            if ($this->isStopRequested($jobExecution)) {
                // Stopped while a worker was starting it, with a storage that replaced the stopped execution above
                throw new JobExecutionStoppedException($jobExecution);
            }

            $this->jobRegistry->get($name)->execute($jobExecution);
        } catch (JobExecutionStoppedException) {
            // The job stopped at a safe point, on request: not a failure
            $status = BatchStatus::Stopped;
            $stopped = true;
        } catch (JobExecutionAlreadyFinishedException $exception) {
            // Ended by another process while it ran: the job execution stored must not be replaced
            $endedElsewhere = $exception;
        } catch (Throwable $exception) {
            $event = new ExceptionEvent($jobExecution, $exception);
            $this->eventDispatcher?->dispatch($event);
            $status = $event->getStatus();
            $jobExecution->addFailureException($exception);
        }

        if ($endedElsewhere !== null) {
            $this->endedElsewhere($jobExecution, $endedElsewhere);
            $this->eventDispatcher?->dispatch(new PostExecuteEvent($jobExecution));

            return;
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
     * The root execution has ended in the storage, in another process: failed as its process seemed dead,
     * or stopped before it started. This execution ends as it was stored, and is not stored again,
     * so that what the other process wrote is kept, a failure for instance.
     * Unless it was stopped, the root execution gets the exception as a failure, in memory, for its caller.
     * A child execution lets the exception through: its parent job stops, then the job executor of the root.
     *
     * @throws JobExecutionAlreadyFinishedException If the execution is a child execution.
     */
    private function endedElsewhere(JobExecution $jobExecution, JobExecutionAlreadyFinishedException $exception): void
    {
        $jobExecution->setEndTime(DefaultTimezone::now($this->clock));
        $jobExecution->setStatus($exception->getStatus());
        $jobExecution->getLogger()->warning(
            'Job execution has ended in another process, it is not stored',
            ['job' => $jobExecution->getJobName(), 'status' => $exception->getStatus()->name],
        );

        if ($jobExecution->getParentExecution() !== null) {
            throw $exception;
        }

        if ($exception->getStatus() !== BatchStatus::Stopped) {
            // The cause, for the caller, as the console command that runs the job: in memory only, it is not stored
            $jobExecution->addFailureException($exception, log: false);
        }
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
