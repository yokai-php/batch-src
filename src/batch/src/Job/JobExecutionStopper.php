<?php

declare(strict_types=1);

namespace Yokai\Batch\Job;

use Psr\Clock\ClockInterface;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\DefaultTimezone;
use Yokai\Batch\Exception\CannotStopJobExecutionException;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

/**
 * Stop a job execution, from any process: the one that runs the job learns it from the storage.
 *
 * A job execution that has not started yet is stopped at once: it will not be executed.
 * A job execution that is running stops at its next safe point, when the {@see JobExecutionTicker} checks the request:
 * after a batch for an {@see ItemJob}, before a child for a {@see JobWithChildJobs}.
 * A job that never calls the ticker runs until its end.
 *
 * The storage decides from the execution it has stored, not from the copy given here,
 * that a worker may have started, or even ended, since it was read.
 */
final readonly class JobExecutionStopper
{
    public function __construct(
        private StoppableJobExecutionStorageInterface $storage,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Stop a job execution, or request it to stop if it is running.
     * The request is about the root execution: stopping a child execution stops its root, and every child.
     * The execution given is updated: it has the Stopped status if it was stopped at once.
     *
     * @throws CannotStopJobExecutionException If the job execution has already ended.
     * @throws CannotStoreJobExecutionException If the request cannot be stored.
     */
    public function stop(JobExecution $execution): void
    {
        $execution = $execution->getRootExecution();
        $status = $execution->getStatus();
        if ($status !== BatchStatus::Pending && $status !== BatchStatus::Running) {
            throw new CannotStopJobExecutionException($execution);
        }

        $now = DefaultTimezone::now($this->clock);
        // The storage stops a pending execution at once, and keeps the request: a worker that has started it
        // meanwhile reads the request when it starts it, and the job stops
        $stopped = $this->storage->requestStop($execution->getJobName(), $execution->getId(), $now);

        if (!$execution->isStopRequested()) {
            $execution->setStopRequestedAt($now);
        }
        if ($stopped) {
            $execution->setStatus(BatchStatus::Stopped);
            if ($execution->getEndTime() === null) {
                $execution->setEndTime($now);
            }
        }
    }
}
