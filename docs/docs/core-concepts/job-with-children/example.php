<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Registry\JobContainer;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/** @var JobExecutionStorageInterface $jobExecutionStorage */
/** @var ClockInterface $clock */

// you can instead use any psr-11 container implementation
// @see https://packagist.org/providers/psr/container-implementation
$container = new JobContainer([
    // here are the jobs you will want to write
    // each job has an identifier so it can be launched later
    'export' => new class implements JobInterface {
        public function execute(JobExecution $jobExecution): void
        {
            $exportSince = new DateTimeImmutable($jobExecution->getRootExecution()->getParameter('since'));
            // your export logic here
        }
    },
    'upload' => new class implements JobInterface {
        public function execute(JobExecution $jobExecution): void
        {
            $pathToUploadExportedFile = $jobExecution->getRootExecution()->getParameter('path');
            // your upload logic here
        }
    },
]);

$job = new JobWithChildJobs(
    ticker: new JobExecutionTicker($jobExecutionStorage, $clock),
    jobExecutor: new JobExecutor(
        jobRegistry: new JobRegistry($container),
        jobExecutionStorage: $jobExecutionStorage,
        eventDispatcher: null, // or any implementation of psr-14 event dispatcher
        clock: $clock,
    ),
    childJobs: ['export', 'upload'], // the jobs to execute
);
