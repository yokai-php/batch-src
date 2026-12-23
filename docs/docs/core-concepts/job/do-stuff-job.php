<?php

declare(strict_types=1);

use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;

final class DoStuffJob implements JobInterface
{
    public function execute(JobExecution $jobExecution): void
    {
        // your stuff here
    }
}
