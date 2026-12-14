<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Symfony\Framework\Fixtures;

use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;

#[AsJob(self::NAME)]
final class DummyJobWithName implements JobInterface
{
    public const NAME = 'export_orders_job';

    public function execute(JobExecution $jobExecution): void
    {
        // dummy
    }
}
