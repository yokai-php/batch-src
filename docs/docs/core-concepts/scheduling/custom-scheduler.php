<?php

declare(strict_types=1);

use Yokai\Batch\JobExecution;
use Yokai\Batch\Trigger\Scheduler\ScheduledJob;
use Yokai\Batch\Trigger\Scheduler\SchedulerInterface;

/**
 * Launches the "daily-report" job on working days, once per day.
 */
final class DailyReportScheduler implements SchedulerInterface
{
    public function get(JobExecution $execution): iterable
    {
        $now = $execution->getStartTime() ?? new DateTimeImmutable();
        if ((int)$now->format('N') > 5) {
            return [];
        }

        $day = $now->format('Y-m-d');

        return [new ScheduledJob('daily-report', ['day' => $day], 'daily-report-' . $day)];
    }
}
