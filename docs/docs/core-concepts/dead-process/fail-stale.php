<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Launcher\JobLauncherInterface;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;

/** @var QueryableJobExecutionStorageInterface $storage */
/** @var ClockInterface $clock */

$job = new FailStaleJobExecutionsJob(
    $storage,
    $clock,
    // a job execution silent for 1 hour is considered dead...
    '1 hour',
    // ...unless its job has a threshold of its own
    ['import_products' => '3 hours', 'send_newsletters' => '10 minutes'],
);

// register it with the other jobs of your application, under the name you like
$registry = JobRegistry::fromJobArray([FailStaleJobExecutionsJob::JOB_NAME => $job]);

// then launch it periodically, with a crontab or a scheduler for instance
/** @var JobLauncherInterface $launcher */
$execution = $launcher->launch(FailStaleJobExecutionsJob::JOB_NAME);
$execution->getSummary()->get('failed'); // the number of job executions marked as failed
