<?php

declare(strict_types=1);

namespace Yokai\Batch\Exception;

use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\JobExecution;

/**
 * Thrown by a job that stops at a safe point, because a stop was requested (see {@see JobExecutionTicker}).
 * The {@see JobExecutor} catches it: the job execution ends with the Stopped status, without failure.
 */
final class JobExecutionStoppedException extends RuntimeException
{
    public function __construct(JobExecution $execution)
    {
        parent::__construct(
            \sprintf(
                'Job execution "%s" of job "%s" was stopped on request.',
                $execution->getId(),
                $execution->getRootExecution()->getJobName(),
            ),
        );
    }
}
