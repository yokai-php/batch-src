<?php

declare(strict_types=1);

namespace App\Job;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Job\AbstractDecoratedJob;
use Yokai\Batch\Launcher\JobLauncherInterface;
use Yokai\Batch\Trigger\Scheduler\CallbackScheduler;
use Yokai\Batch\Trigger\Scheduler\TimeScheduler;
use Yokai\Batch\Trigger\TriggerScheduledJobsJob;

#[AsJob(self::NAME)]
final class TriggerScheduledJobs extends AbstractDecoratedJob
{
    public const NAME = 'trigger-scheduled-jobs';

    public function __construct(
        JobLauncherInterface $jobLauncher, // the default job launcher is autowired
        #[Autowire(service: 'yokai_batch.clock')]
        ClockInterface $clock, // the clock used by the bundle
    ) {
        parent::__construct(
            new TriggerScheduledJobsJob(
                [
                    new TimeScheduler([
                        [
                            new DateTimeImmutable('2030-01-01 00:00:00'),
                            'open-new-year-sales',
                            [],
                            'new-year-sales-2030',
                        ],
                    ], $clock),
                    new CallbackScheduler([
                        [fn() => (int)$clock->now()->format(
                            'N'
                        ) === 1, 'weekly-report', [], 'weekly-report-' . $clock->now()->format(
                            'o-W'
                        )],
                    ]),
                ],
                $jobLauncher,
            ),
        );
    }
}
