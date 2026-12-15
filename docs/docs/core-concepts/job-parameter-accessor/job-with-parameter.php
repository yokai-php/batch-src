<?php

declare(strict_types=1);

use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\Parameters\JobParameterAccessorInterface;
use Yokai\Batch\JobExecution;

final class FooJob implements JobInterface
{
    public function __construct(
        private JobParameterAccessorInterface $path,
    ) {
    }

    public function execute(JobExecution $jobExecution): void
    {
        /** @var string $path */
        $path = $this->path->get($jobExecution);
        // do something with $path
    }
}
