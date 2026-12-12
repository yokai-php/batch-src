<?php

declare(strict_types=1);

namespace Yokai\Batch\Exception;

use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\JobExecution;

/**
 * Thrown by the {@see JobExecutionStopper} when a job execution cannot be stopped, because it has already ended.
 */
final class CannotStopJobExecutionException extends RuntimeException
{
    public function __construct(JobExecution $execution)
    {
        parent::__construct(
            \sprintf(
                'Job execution "%s" of job "%s" cannot be stopped: it has already ended, with the %s status.',
                $execution->getId(),
                $execution->getJobName(),
                $execution->getStatus()->name,
            ),
        );
    }
}
