<?php

declare(strict_types=1);

use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Launcher\SimpleJobLauncher;
use Yokai\Batch\Registry\JobContainer;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Storage\NullJobExecutionStorage;

// you can instead use any psr/container implementation
// @see https://packagist.org/providers/psr/container-implementation
$jobs = new JobContainer([
    'your.job.name' => new class implements JobInterface {
        public function execute(JobExecution $jobExecution): void
        {
            // your business logic
        }
    },
]);
$jobExecutionStorage = new NullJobExecutionStorage();
// you can instead use any psr/clock implementation
$clock = new SystemClock();

$launcher = new SimpleJobLauncher(
    new JobExecutionAccessor(
        new JobExecutionFactory(
            new UniqidJobExecutionIdGenerator(),
            new NullJobExecutionParametersBuilder(),
            new InMemoryJobExecutionLoggerFactory($clock),
            $clock,
        ),
        $jobExecutionStorage,
    ),
    new JobExecutor(new JobRegistry($jobs), $jobExecutionStorage, null, $clock),
);

$execution = $launcher->launch('your.job.name', ['job' => ['configuration']]);
