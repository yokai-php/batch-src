<?php

declare(strict_types=1);

namespace App\Job;

use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;

#[AsJob(self::NAME)]
final class ImportUserJob implements JobInterface
{
    public const NAME = 'import.user';

    public function execute(JobExecution $jobExecution): void
    {
        // TODO: Implement execute() method.
    }
}
