<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\JobExecutionStoppedException;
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

    public function testStopRequestedWhileAChildRuns(): void
    {
        $ticker = new JobExecutionTicker($this->storage, new SystemClock());
        $execution = $this->execute(
            [
                'import' => $this->child(),
                // Like an item job: the child stops at its next safe point
                'transform' => $this->child(requestStop: true, tick: $ticker),
                'report' => $this->child(),
            ],
            $ticker,
        );

        self::assertStatusSame(BatchStatus::Stopped, $execution);
        self::assertSame([], $execution->getAllFailures());
        self::assertNotNull($import = $execution->getChildExecution('import'));
        self::assertStatusSame(BatchStatus::Completed, $import);
        self::assertNotNull($transform = $execution->getChildExecution('transform'));
        self::assertStatusSame(BatchStatus::Stopped, $transform);
        self::assertNotNull($report = $execution->getChildExecution('report'));
        self::assertStatusSame(BatchStatus::Abandoned, $report);
        self::assertNull($report->getSummary()->get('executed'));
        self::assertLogsContains('INFO: Child job stopped on request {"job":"transform"}', $execution);
        self::assertLogsContains('WARNING: Child job will not be executed {"job":"report"}', $execution);
        self::assertLogsContains('INFO: Job stopped on request {"job":"test"', $execution);
        self::assertLogsNotContains('ERROR', $execution);
    }

    public function testStopRequestedDuringTheLastBatchOfAChild(): void
    {
        $ticker = new JobExecutionTicker($this->storage, new SystemClock());
        $execution = $this->execute(
            [
                // Like an item job during its last batch: it completes, and stores its progress
                'import' => $this->child(requestStop: true, tick: $ticker, stoppable: false),
                'report' => $this->child(),
            ],
            $ticker,
        );

        // The progress was stored a moment ago by the child: the stop is checked before the next child anyway
        self::assertStatusSame(BatchStatus::Stopped, $execution);
        self::assertNotNull($import = $execution->getChildExecution('import'));
        self::assertStatusSame(BatchStatus::Completed, $import);
        self::assertNotNull($report = $execution->getChildExecution('report'));
        self::assertStatusSame(BatchStatus::Abandoned, $report);
        self::assertNull($report->getSummary()->get('executed'));
    }

    public function testStopRequestedBeforeAChild(): void
    {
        $execution = $this->execute(
            [
                // A child that never checks for a stop request
                'import' => $this->child(requestStop: true),
                'report' => $this->child(),
            ],
            // The progress is stored after each child: the job does not stop there, but before the next child
            new JobExecutionTicker($this->storage, new SystemClock(), 0),
        );

        self::assertStatusSame(BatchStatus::Stopped, $execution);
        self::assertNotNull($import = $execution->getChildExecution('import'));
        self::assertStatusSame(BatchStatus::Completed, $import);
        self::assertNotNull($report = $execution->getChildExecution('report'));
        self::assertStatusSame(BatchStatus::Abandoned, $report);
        self::assertNull($report->getSummary()->get('executed'));
        self::assertLogsContains('INFO: Job stopped on request {"job":"test"', $execution);
    }

    public function testCompletesWhenAStopIsRequestedDuringTheLastChildThatNeverStops(): void
    {
        $execution = $this->execute(
            [
                'import' => $this->child(),
                'report' => $this->child(requestStop: true),
            ],
            // The progress is stored after the last child: the job does not stop there
            new JobExecutionTicker($this->storage, new SystemClock(), 0),
        );

        // Every child was executed: the job completes
        self::assertStatusSame(BatchStatus::Completed, $execution);
        self::assertNotNull($report = $execution->getChildExecution('report'));
        self::assertStatusSame(BatchStatus::Completed, $report);
    }

    public function testStopsWhenTheLastChildIsStoppedOnRequest(): void
    {
        $ticker = new JobExecutionTicker($this->storage, new SystemClock());
        $execution = $this->execute(
            [
                'import' => $this->child(),
                'report' => $this->child(requestStop: true, tick: $ticker),
            ],
            $ticker,
        );

        self::assertStatusSame(BatchStatus::Stopped, $execution);
        self::assertNotNull($report = $execution->getChildExecution('report'));
        self::assertStatusSame(BatchStatus::Stopped, $report);
        self::assertLogsContains('INFO: Job stopped on request {"job":"test"', $execution);
    }

    public function testChildStoppedWithoutRequest(): void
    {
        $execution = $this->execute([
            'import' => new class implements JobInterface {
                public function execute(JobExecution $jobExecution): void
                {
                    // Stopped by the job itself, no stop was requested
                    throw new JobExecutionStoppedException($jobExecution);
                }
            },
            'report' => $this->child(),
        ]);

        // The status of the child is replicated, as any unsuccessful status
        self::assertStatusSame(BatchStatus::Stopped, $execution);
        self::assertNotNull($report = $execution->getChildExecution('report'));
        self::assertStatusSame(BatchStatus::Abandoned, $report);
        self::assertLogsContains('ERROR: Child job did not executed successfully {"job":"import"}', $execution);
        self::assertLogsContains('ERROR: Job did not executed successfully {"job":"test"', $execution);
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
     * A child that counts its executions in its summary,
     * and can request a stop of its root execution, as another process would, then call the ticker.
     */
    private function child(
        bool $requestStop = false,
        JobExecutionTicker|null $tick = null,
        bool $stoppable = true,
    ): JobInterface {
        return new class($this->storage, $requestStop, $tick, $stoppable) implements JobInterface {
            public function __construct(
                private readonly InMemoryJobExecutionStorage $storage,
                private readonly bool $requestStop,
                private readonly JobExecutionTicker|null $ticker,
                private readonly bool $stoppable,
            ) {
            }

            public function execute(JobExecution $jobExecution): void
            {
                $jobExecution->getSummary()->increment('executed');
                if ($this->requestStop) {
                    $root = $jobExecution->getRootExecution();
                    $this->storage->requestStop($root->getJobName(), $root->getId(), new DateTimeImmutable());
                }
                $this->ticker?->tick($jobExecution, force: true, stoppable: $this->stoppable);
            }
        };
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
