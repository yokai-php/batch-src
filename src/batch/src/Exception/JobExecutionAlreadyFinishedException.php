<?php

declare(strict_types=1);

namespace Yokai\Batch\Exception;

use Yokai\Batch\BatchStatus;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/**
 * Thrown by {@see JobExecutionStorageInterface::store()} when the job execution given is pending or running,
 * while the one stored has ended, in another process: failed by the {@see FailStaleJobExecutionsJob}
 * while its process was still alive, or stopped before it started, for instance.
 * A job execution that has ended is never stored back as pending or running.
 * The {@see JobExecutor} catches it: the job stops, and the job execution stored is left as it is.
 */
final class JobExecutionAlreadyFinishedException extends RuntimeException
{
    public function __construct(
        string $jobName,
        string $executionId,
        /**
         * The status of the job execution stored.
         */
        private readonly BatchStatus $status,
    ) {
        parent::__construct(
            \sprintf(
                'Job execution "%s" of job "%s" has ended in another process, with the %s status: it is not stored again.',
                $executionId,
                $jobName,
                $status->name,
            ),
        );
    }

    public function getStatus(): BatchStatus
    {
        return $this->status;
    }
}
