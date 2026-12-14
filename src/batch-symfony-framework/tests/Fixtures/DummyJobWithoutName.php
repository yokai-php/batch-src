<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Symfony\Framework\Fixtures;

use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;

#[AsJob]
final class DummyJobWithoutName implements JobInterface
{
    public function execute(JobExecution $jobExecution): void
    {
        // dummy
    }
}
