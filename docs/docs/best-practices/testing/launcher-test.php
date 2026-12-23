<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Yokai\Batch\Launcher\JobLauncherInterface;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Factory\SequenceJobExecutionIdGenerator;
use Yokai\Batch\Test\Launcher\BufferingJobLauncher;

final class ReportScheduler
{
    public function __construct(
        private JobLauncherInterface $launcher,
    ) {
    }

    public function scheduleMonthlyReport(int $year, int $month): string
    {
        return $this->launcher->launch('monthly-report', ['year' => $year, 'month' => $month])->getId();
    }
}

final class ReportSchedulerTest extends TestCase
{
    public function testMonthlyReportIsLaunched(): void
    {
        $launcher = new BufferingJobLauncher(
            new SequenceJobExecutionIdGenerator(['first', 'second']),
            new FrozenClock(new DateTimeImmutable('2026-11-30 23:00:00')),
        );
        $scheduler = new ReportScheduler($launcher);

        $id = $scheduler->scheduleMonthlyReport(2026, 11);

        self::assertSame('first', $id);
        self::assertCount(1, $launcher->getExecutions());

        $execution = $launcher->getExecutions()[0];
        self::assertSame('monthly-report', $execution->getJobName());
        self::assertSame('first', $execution->getId());
        self::assertSame(2026, $execution->getParameter('year'));
        self::assertSame(11, $execution->getParameter('month'));
        self::assertEquals(new DateTimeImmutable('2026-11-30 23:00:00'), $execution->getLaunchedAt());
    }
}
