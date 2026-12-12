<?php

declare(strict_types=1);

namespace Yokai\Batch\Storage;

use DateTimeInterface;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Exception\RuntimeException;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Job\JobExecutionTicker;

/**
 * A storage that keeps the stop requests of job executions, so that a job can be stopped while it runs,
 * from another process, possibly on another machine (see {@see JobExecutionStopper}).
 *
 * The request is kept apart from the rest of the job execution:
 * {@see JobExecutionStorageInterface::store()} never removes it,
 * as the process that runs the job keeps storing the job execution it has in memory.
 */
interface StoppableJobExecutionStorageInterface extends JobExecutionStorageInterface
{
    /**
     * Record that a stop of a job execution was requested, without changing anything else of it.
     * A request already recorded is kept, with its date.
     *
     * @throws CannotStoreJobExecutionException If the request cannot be recorded,
     *                                          for instance because the job execution is not stored.
     */
    public function requestStop(string $jobName, string $executionId, DateTimeInterface $requestedAt): void;

    /**
     * Whether a stop of a job execution was requested: false if the job execution is not stored.
     * Called by the job execution that is running (see {@see JobExecutionTicker}), it should cost little.
     *
     * @throws RuntimeException If the storage cannot be read.
     */
    public function isStopRequested(string $jobName, string $executionId): bool;
}
