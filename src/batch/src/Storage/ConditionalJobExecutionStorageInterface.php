<?php

declare(strict_types=1);

namespace Yokai\Batch\Storage;

use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\JobExecution;

/**
 * A storage that stores a job execution on a condition on the one stored, decided in the same operation as the write:
 * another process cannot change the job execution stored between the check and the write.
 *
 * The {@see FailStaleJobExecutionsJob} uses it to mark a job execution as failed only if it is still running:
 * a job execution that its process ended meanwhile is left as it is.
 */
interface ConditionalJobExecutionStorageInterface extends JobExecutionStorageInterface
{
    /**
     * Store the execution only if the one stored is running.
     * Like {@see JobExecutionStorageInterface::store()}, a stop request stored is kept.
     *
     * @return bool Whether the execution was stored: false if the one stored is not running, or is not stored.
     *
     * @throws CannotStoreJobExecutionException
     */
    public function storeIfRunning(JobExecution $execution): bool;
}
