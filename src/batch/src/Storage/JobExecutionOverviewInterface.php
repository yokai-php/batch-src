<?php

declare(strict_types=1);

namespace Yokai\Batch\Storage;

use DateTimeInterface;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\JobExecution;

/**
 * What both a {@see JobExecution} and a {@see JobExecutionOverview} tell about a job execution:
 * its identity, its status, and its dates.
 *
 * Accept this interface when you only need these information,
 * for instance in a voter that decides about the executions listed in the user interface.
 */
interface JobExecutionOverviewInterface
{
    /**
     * The job execution id.
     */
    public function getId(): string;

    /**
     * The job name.
     */
    public function getJobName(): string;

    /**
     * The status in which the job execution is.
     */
    public function getStatus(): BatchStatus;

    /**
     * The date and time when the job started, null if not started yet.
     */
    public function getStartTime(): DateTimeInterface|null;

    /**
     * The date and time when the job finished, null if not finished yet.
     */
    public function getEndTime(): DateTimeInterface|null;

    /**
     * The date and time when the job was launched, null if not launched yet.
     */
    public function getLaunchedAt(): DateTimeInterface|null;
}
