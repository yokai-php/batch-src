<?php

declare(strict_types=1);

use League\Flysystem\Filesystem;
use Yokai\Batch\Bridge\League\Flysystem\Scheduler\FileFoundScheduler;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;

/** @var Filesystem $filesystem */

$scheduler = new FileFoundScheduler(
    filesystem: $filesystem,
    location: new StaticValueParameterAccessor('inbox/orders.csv'),
    jobName: 'import-orders',
    // an array, or a closure that receives the job execution of the job that triggers the other ones
    parameters: fn(JobExecution $trigger) => ['file' => 'inbox/orders.csv'],
    // a string, or a closure that receives the same job execution
    executionId: null,
);
