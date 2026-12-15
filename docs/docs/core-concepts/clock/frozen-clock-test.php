<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;

final class ExportJobTest extends TestCase
{
    public function testDates(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-01-01 10:00:00'));
        $job = new class($clock) implements JobInterface {
            public function __construct(
                private FrozenClock $clock,
            ) {
            }

            public function execute(JobExecution $jobExecution): void
            {
                // pretend the export takes a minute and a half
                $this->clock->advance('PT1M30S');
            }
        };
        $executor = new JobExecutor(
            JobRegistry::fromJobArray(['export' => $job]),
            new InMemoryJobExecutionStorage(),
            null,
            $clock,
        );

        $execution = JobExecution::createRoot('123', 'export', new NullJobExecutionLogger());
        $executor->execute($execution);

        self::assertEquals(new DateTimeImmutable('2026-01-01 10:00:00'), $execution->getStartTime());
        self::assertEquals(new DateTimeImmutable('2026-01-01 10:01:30'), $execution->getEndTime());
        self::assertSame('00:01:30', $execution->getDuration()?->format('%H:%I:%S'));
    }
}
