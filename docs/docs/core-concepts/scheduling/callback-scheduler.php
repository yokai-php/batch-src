<?php

declare(strict_types=1);

use Yokai\Batch\JobExecution;
use Yokai\Batch\Trigger\Scheduler\CallbackScheduler;

/** @var callable(): int $countPendingOrders */

$scheduler = new CallbackScheduler([
    // [condition, job name, job parameters, job execution id]
    [fn() => (int)\date('N') === 1, 'weekly-report', [], 'weekly-report-' . \date('o-W')],
    [fn() => $countPendingOrders() >= 100, 'process-orders', ['limit' => 100], null], // no id: processing the orders makes the condition false
    [
        // the condition receives the job execution of the job that triggers the other ones
        fn(JobExecution $trigger) => $trigger->getStartTime()?->format('H') === '03',
        'cleanup',
        [],
        'cleanup-' . \date('Y-m-d'),
    ],
]);
