<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Yokai\Batch\Trigger\Scheduler\TimeScheduler;

/** @var ClockInterface $clock gives the current time, when the scheduling job execution has not started */

$scheduler = new TimeScheduler([
    // [date, job name, job parameters, job execution id]
    [new DateTimeImmutable('2030-01-01 00:00:00'), 'open-new-year-sales', [], 'new-year-sales-2030'],
    [new DateTimeImmutable('2030-02-01 08:00:00'), 'send-newsletter', ['segment' => 'all'], 'newsletter-2030-02'],
], $clock);
