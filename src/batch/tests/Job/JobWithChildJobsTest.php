<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;
use Yokai\Batch\Tests\Dummy\SpyJobExecutionStorage;

final class JobWithChildJobsTest extends TestCase
{
    private InMemoryJobExecutionStorage $storage;

    protected function setUp(): void
    {
        $this->storage = new InMemoryJobExecutionStorage();
    }

    public function test(): void
    {
        $execution = $this->execute([
            'import' => new class implements JobInterface {
                public function execute(JobExecution $jobExecution): void
                {
                    $jobExecution->getSummary()->set('executed', true);
                }
            },
            'report' => new class implements JobInterface {
                public function execute(JobExecution $jobExecution): void
                {
                    $jobExecution->getSummary()->set('executed', true);
                }
            },
        ]);

        self::assertStatusSame(BatchStatus::Completed, $execution);
        self::assertCount(2, $execution->getChildExecutions());
        self::assertNotNull($import = $execution->getChildExecution('import'));
        self::assertStatusSame(BatchStatus::Completed, $import);
        self::assertTrue($import->getSummary()->get('executed'));
        self::assertLogsContains('DEBUG: Starting child job {"job":"import"}', $execution);
        self::assertLogsContains('INFO: Child job executed successfully {"job":"import"}', $execution);
        self::assertNotNull($report = $execution->getChildExecution('report'));
        self::assertStatusSame(BatchStatus::Completed, $report);
        self::assertTrue($report->getSummary()->get('executed'));
        self::assertLogsContains('DEBUG: Starting child job {"job":"report"}', $execution);
        self::assertLogsContains('INFO: Child job executed successfully {"job":"report"}', $execution);
    }

    public function testNoChildren(): void
    {
        $execution = $this->execute([]);

        self::assertStatusSame(BatchStatus::Completed, $execution);
        self::assertCount(0, $execution->getChildExecutions());
        self::assertLogsNotContains('Child job executed successfully', $execution);
        self::assertLogsNotContains('Child job did not executed successfully', $execution);
    }

    public function testFirstChildFailing(): void
    {
        $execution = $this->execute([
            'import' => new class implements JobInterface {
                public function execute(JobExecution $jobExecution): void
                {
                    throw new \RuntimeException('Expected failure');
                }
            },
            'report' => new class implements JobInterface {
                public function execute(JobExecution $jobExecution): void
                {
                    throw new \LogicException('Should never be executed');
                }
            },
        ]);

        self::assertStatusSame(BatchStatus::Failed, $execution);
        self::assertCount(2, $execution->getChildExecutions());
        self::assertNotNull($import = $execution->getChildExecution('import'));
        self::assertStatusSame(BatchStatus::Failed, $import);
        self::assertLogsContains('ERROR: Child job did not executed successfully {"job":"import"', $execution);
        self::assertNotNull($report = $execution->getChildExecution('report'));
        self::assertStatusSame(BatchStatus::Abandoned, $report);
        self::assertLogsContains('WARNING: Child job will not be executed {"job":"report"}', $execution);
    }

    /**
     * @param list<string> $expected The status of each child, each time the execution was stored by the ticker.
     */
    #[DataProvider('progress')]
    public function testStoresTheProgressBetweenChildren(int $interval, array $expected): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
        $ticked = new SpyJobExecutionStorage(fn(JobExecution $execution) => \implode(', ', \array_map(
            fn(JobExecution $child) => $child->getJobName() . ':' . $child->getStatus()->name,
            $execution->getChildExecutions(),
        )));
        $job = new class($clock) implements JobInterface {
            public function __construct(
                private readonly FrozenClock $clock,
            ) {
            }

            public function execute(JobExecution $jobExecution): void
            {
                $this->clock->advance('PT1S');
            }
        };

        $this->execute(
            ['import' => $job, 'report' => $job],
            new JobExecutionTicker($ticked, $clock, $interval),
            $clock,
        );

        self::assertSame($expected, $ticked->getStored());
    }

    public static function progress(): \Generator
    {
        yield 'Stored between children' => [
            0,
            ['import:Completed', 'import:Completed, report:Completed', 'import:Completed, report:Completed'],
        ];
        yield 'Stored after the last child only' => [
            5,
            ['import:Completed, report:Completed'],
        ];
    }

    public function testUsesTheIntervalOfTheJobExecuted(): void
    {
        $ticked = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getJobName());
        $child = new class implements JobInterface {
            public function execute(JobExecution $jobExecution): void
            {
            }
        };
        $job = JobWithChildJobs::withAnonymousChildren(
            ['import' => $child, 'report' => $child],
            $this->storage,
            new SystemClock(),
            null,
            new JobExecutionTicker($ticked, new SystemClock(), 5, ['nested' => 0]),
        );

        $root = JobExecution::createRoot('123', 'root', new InMemoryJobExecutionLogger(new SystemClock()));
        $root->addChildExecution($nested = $root->createChildExecution('nested'));
        $job->execute($nested);

        // The interval of the nested job applies: the root execution is stored after each child, and at the end
        self::assertSame(['root', 'root', 'root'], $ticked->getStored());
    }

    /**
     * @param array<string, JobInterface> $children
     */
    private function execute(
        array $children,
        JobExecutionTicker|null $ticker = null,
        ClockInterface $clock = new SystemClock(),
    ): JobExecution {
        (new JobExecutor(
            JobRegistry::fromJobArray([
                'test' => JobWithChildJobs::withAnonymousChildren(
                    $children,
                    $this->storage,
                    $clock,
                    null,
                    $ticker,
                ),
            ]),
            $this->storage,
            null,
            $clock,
        ))->execute(
            $execution = JobExecution::createRoot('650c0f7907774', 'test', new InMemoryJobExecutionLogger(
                new SystemClock()
            ))
        );

        return $execution;
    }

    private static function assertStatusSame(BatchStatus $expected, JobExecution $execution): void
    {
        self::assertSame($expected, $execution->getStatus());
    }

    private static function assertLogsContains(string $expected, JobExecution $execution): void
    {
        self::assertStringContainsString($expected, $execution->getLogger()->getLogsContent());
    }

    private static function assertLogsNotContains(string $expected, JobExecution $execution): void
    {
        self::assertStringNotContainsString($expected, $execution->getLogger()->getLogsContent());
    }
}
