<?php

declare(strict_types=1);

namespace Yokai\Batch;

use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\Launcher\JobLauncherInterface;

/**
 * The status of a job execution.
 */
enum BatchStatus: int
{
    /**
     * The job execution has not started yet.
     * This is usually because you are using an asynchronous {@see JobLauncherInterface}.
     */
    case Pending = 1;

    /**
     * The job execution has started and is not finished.
     */
    case Running = 2;

    /**
     * The job execution was stopped before its end, usually on request (see {@see JobExecutionStopper}):
     * it stopped at a safe point, or it was stopped before it started.
     */
    case Stopped = 3;

    /**
     * The job execution has finished without error.
     */
    case Completed = 4;

    /**
     * The job execution was not and won't be executed.
     * This is usually because you had a {@see JobWithChildJobs}
     * and one of your siblings job execution has failed.
     */
    case Abandoned = 5;

    /**
     * An error occurred during the job execution.
     * Try finding more information in {@see JobExecution::$failures}.
     */
    case Failed = 6;

    /**
     * Executed and not succeed.
     */
    public function isUnsuccessful(): bool
    {
        return \in_array($this, [self::Abandoned, self::Stopped, self::Failed], true);
    }

    /**
     * Executed and succeed.
     */
    public function isSuccessful(): bool
    {
        return $this === self::Completed;
    }

    /**
     * Not executed yet.
     */
    public function isExecutable(): bool
    {
        return $this === self::Pending;
    }

    /**
     * Ended: neither pending nor running. A job execution that has ended never runs again,
     * and the storages of the library never store it back as pending or running.
     */
    public function isFinished(): bool
    {
        return $this !== self::Pending && $this !== self::Running;
    }

    /**
     * The rank of this status when a job execution changes status: a status never replaces one of higher precedence
     * (see {@see JobExecution::setStatus()}).
     * Unlike the value, which never changes as it is stored, a job execution that was stopped is not completed,
     * and an error wins over everything: Pending, Running, Completed, Stopped, Abandoned, Failed.
     */
    public function precedence(): int
    {
        return match ($this) {
            self::Pending => 1,
            self::Running => 2,
            self::Completed => 3,
            self::Stopped => 4,
            self::Abandoned => 5,
            self::Failed => 6,
        };
    }
}
