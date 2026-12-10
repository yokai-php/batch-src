<?php

declare(strict_types=1);

namespace App\Scheduler;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Yokai\Batch\Bridge\Symfony\Messenger\LaunchJobMessage;

#[AsSchedule('batch')]
final class BatchScheduleProvider implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        // the conditions are evaluated by the trigger job, every minute
        return (new Schedule())->add(
            RecurringMessage::every('1 minute', new LaunchJobMessage('trigger-scheduled-jobs')),
        );
    }
}
