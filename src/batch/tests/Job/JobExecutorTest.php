<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job;

use DateTimeImmutable;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Throwable;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Event\ExceptionEvent;
use Yokai\Batch\Event\PostExecuteEvent;
use Yokai\Batch\Event\PreExecuteEvent;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Exception\JobExecutionStoppedException;
use Yokai\Batch\Failure;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;
use Yokai\Batch\Tests\Dummy\DebugEventDispatcher;
use Yokai\Batch\Tests\Dummy\SpyJobExecutionStorage;
use Yokai\Batch\Warning;

final class JobExecutorTest extends TestCase
{
    private Stub&JobInterface $job;
    private DebugEventDispatcher $dispatcher;
    private FrozenClock $clock;
    private JobExecutor $executor;

    protected function setUp(): void
    {
        $this->job = $this->createMock(JobInterface::class);
        $this->dispatcher = new DebugEventDispatcher();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-12 13:00:00'));
        $this->executor = new JobExecutor(
            JobRegistry::fromJobArray(['test.job_executor' => $this->job]),
            new InMemoryJobExecutionStorage(),
            $this->dispatcher,
            $this->clock,
        );
    }

    public function testLaunch(): void
    {
        $execution = JobExecution::createRoot('123', 'test.job_executor', new InMemoryJobExecutionLogger($this->clock));
        $this->job->expects($this->once())
            ->method('execute')
            ->with($execution)
            ->willReturnCallback(function (JobExecution $execution): void {
                $execution->getSummary()->set('foo', 'FOO');
                $execution->addWarning(new Warning('Test warning on purpose'));
                $this->clock->advance('PT1H2M3S');
            });

        $this->executor->execute($execution);

        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:00'), $execution->getStartTime());
        self::assertEquals(new DateTimeImmutable('2026-12-12 14:02:03'), $execution->getEndTime());
        self::assertSame(BatchStatus::Completed, $execution->getStatus());
        self::assertSame('FOO', $execution->getSummary()->get('foo'));
        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString('[2026-12-12 13:00:00] DEBUG: Starting job', $logs);
        self::assertStringContainsString(
            '[2026-12-12 14:02:03] INFO: Job executed successfully {"job":"test.job_executor","duration":"01h 02m 03s"}',
            $logs,
        );
        self::assertStringContainsString('DEBUG: Job produced summary', $logs);
        $events = $this->dispatcher->getEvents();
        self::assertCount(2, $events);
        self::assertInstanceOf(PreExecuteEvent::class, $events[0] ?? null);
        self::assertInstanceOf(PostExecuteEvent::class, $events[1] ?? null);
    }

    #[DataProvider('errors')]
    public function testLaunchJobCatchErrors(Throwable $error): void
    {
        $execution = JobExecution::createRoot('123', 'test.job_executor', new InMemoryJobExecutionLogger($this->clock));
        $this->job->expects($this->once())
            ->method('execute')
            ->with($execution)
            ->willReturnCallback(function () use ($error): void {
                $this->clock->advance('PT5S');

                throw $error;
            });

        $this->executor->execute($execution);

        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:00'), $execution->getStartTime());
        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:05'), $execution->getEndTime());
        self::assertSame(BatchStatus::Failed, $execution->getStatus());
        self::assertSame($error::class, $execution->getFailures()[0]->getClass());
        self::assertSame($error->getMessage(), $execution->getFailures()[0]->getMessage());
        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString('DEBUG: Starting job', $logs);
        self::assertStringContainsString(
            'ERROR: Job did not executed successfully {"job":"test.job_executor","duration":"00h 00m 05s"}',
            $logs,
        );
        $events = $this->dispatcher->getEvents();
        self::assertCount(3, $events);
        self::assertInstanceOf(PreExecuteEvent::class, $events[0] ?? null);
        self::assertInstanceOf(ExceptionEvent::class, $events[1] ?? null);
        self::assertInstanceOf(PostExecuteEvent::class, $events[2] ?? null);
    }

    public function testLaunchErrorWithStatusListener(): void
    {
        $execution = JobExecution::createRoot('123', 'test.job_executor', new InMemoryJobExecutionLogger($this->clock));
        $this->job->expects($this->once())
            ->method('execute')
            ->with($execution)
            ->willThrowException($exception = new \RuntimeException());

        $this->dispatcher->addListener(
            ExceptionEvent::class,
            function (ExceptionEvent $event) use ($exception) {
                Assert::assertSame($exception, $event->getException());
                $event->setStatus(BatchStatus::Completed);
            },
        );

        $this->executor->execute($execution);

        self::assertNotNull($execution->getStartTime());
        self::assertNotNull($execution->getEndTime());
        self::assertSame(BatchStatus::Completed, $execution->getStatus());
        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString('DEBUG: Starting job', $logs);
        self::assertStringContainsString('INFO: Job executed successfully', $logs);
        $events = $this->dispatcher->getEvents();
        self::assertCount(3, $events);
        self::assertInstanceOf(PreExecuteEvent::class, $events[0] ?? null);
        self::assertInstanceOf(ExceptionEvent::class, $events[1] ?? null);
        self::assertInstanceOf(PostExecuteEvent::class, $events[2] ?? null);
    }

    public function testLaunchJobStoppedOnRequest(): void
    {
        $execution = JobExecution::createRoot('123', 'test.job_executor', new InMemoryJobExecutionLogger($this->clock));
        $this->job->expects($this->once())
            ->method('execute')
            ->with($execution)
            ->willReturnCallback(function (JobExecution $execution): void {
                $this->clock->advance('PT5S');

                throw new JobExecutionStoppedException($execution);
            });

        $this->executor->execute($execution);

        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:05'), $execution->getEndTime());
        self::assertSame(BatchStatus::Stopped, $execution->getStatus());
        self::assertSame([], $execution->getFailures());
        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString(
            'INFO: Job stopped on request {"job":"test.job_executor","duration":"00h 00m 05s"}',
            $logs,
        );
        self::assertStringNotContainsString('ERROR', $logs);
        $events = $this->dispatcher->getEvents();
        self::assertCount(2, $events);
        self::assertInstanceOf(PreExecuteEvent::class, $events[0] ?? null);
        self::assertInstanceOf(PostExecuteEvent::class, $events[1] ?? null);
    }

    public function testLaunchJobEndedElsewhereBeforeItStarts(): void
    {
        // A worker received the execution while it was pending, it was stopped before the worker stores it
        $stopped = JobExecution::createRoot('123', 'test.job_executor', new InMemoryJobExecutionLogger($this->clock));
        $stopped->setStatus(BatchStatus::Stopped);
        $storage = new InMemoryJobExecutionStorage($stopped);
        $executor = new JobExecutor(
            JobRegistry::fromJobArray(['test.job_executor' => $this->job]),
            $storage,
            $this->dispatcher,
            $this->clock,
        );
        $this->job->expects($this->never())
            ->method('execute');

        $execution = JobExecution::createRoot('123', 'test.job_executor', new InMemoryJobExecutionLogger($this->clock));
        $executor->execute($execution);

        self::assertSame(BatchStatus::Stopped, $execution->getStatus());
        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:00'), $execution->getEndTime());
        self::assertSame($stopped, $storage->retrieve('test.job_executor', '123'), 'What was stored is kept');
        self::assertSame(BatchStatus::Stopped, $stopped->getStatus());
        self::assertStringContainsString(
            'WARNING: Job execution has ended in another process, it is not stored {"job":"test.job_executor","status":"Stopped"}',
            $execution->getLogger()->getLogsContent(),
        );
        self::assertCount(0, $this->dispatcher->getEvents());
    }

    public function testLaunchJobStoppedWhileItStartsWithAStorageThatReplacesTheStoppedExecution(): void
    {
        // A storage that keeps the stop requests, and stores a running execution over the stopped one
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getStatus());
        $storage->requestStop('test.job_executor', '123', $this->clock->now());
        $executor = new JobExecutor(
            JobRegistry::fromJobArray(['test.job_executor' => $this->job]),
            $storage,
            $this->dispatcher,
            $this->clock,
        );
        $this->job->expects($this->never())
            ->method('execute');

        $execution = JobExecution::createRoot('123', 'test.job_executor', new InMemoryJobExecutionLogger($this->clock));
        $executor->execute($execution);

        // The job is not executed, and the execution is stored again, stopped
        self::assertSame(BatchStatus::Stopped, $execution->getStatus());
        self::assertSame([BatchStatus::Running, BatchStatus::Stopped], $storage->getStored());
    }

    public function testLaunchJobEndedElsewhereWhileItRuns(): void
    {
        $storage = new InMemoryJobExecutionStorage();
        $ticker = new JobExecutionTicker($storage, $this->clock);
        $failed = self::failedElsewhere('123', 'test.job_executor');
        $job = new class($storage, $ticker, $failed) implements JobInterface {
            public function __construct(
                private InMemoryJobExecutionStorage $storage,
                private JobExecutionTicker $ticker,
                private JobExecution $failed,
            ) {
            }

            public function execute(JobExecution $jobExecution): void
            {
                // Its process seemed dead: another process marked it as failed, then the job stores its progress
                $this->storage->store($this->failed);
                $this->ticker->tick($jobExecution, force: true);
                Assert::fail('The job stops when storing its progress');
            }
        };
        $this->job->expects($this->never())
            ->method('execute');
        $executor = new JobExecutor(
            JobRegistry::fromJobArray(['test.job_executor' => $job]),
            $storage,
            $this->dispatcher,
            $this->clock,
        );

        $execution = JobExecution::createRoot('123', 'test.job_executor', new InMemoryJobExecutionLogger($this->clock));
        $this->clock->advance('PT5S');
        $executor->execute($execution);

        self::assertSame(BatchStatus::Failed, $execution->getStatus());
        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:05'), $execution->getEndTime());
        // The cause, for the caller: in memory only
        self::assertCount(1, $execution->getFailures());
        self::assertSame(JobExecutionAlreadyFinishedException::class, $execution->getFailures()[0]->getClass());
        self::assertSame(
            'Job execution "123" of job "test.job_executor" has ended in another process, with the Failed status:'
            . ' it is not stored again.',
            $execution->getFailures()[0]->getMessage(),
        );
        self::assertSame($failed, $storage->retrieve('test.job_executor', '123'), 'What was stored is kept');
        self::assertCount(1, $failed->getFailures());
        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString(
            'WARNING: Job execution has ended in another process, it is not stored',
            $logs
        );
        self::assertStringNotContainsString('Job executed successfully', $logs);
        $events = $this->dispatcher->getEvents();
        self::assertCount(2, $events);
        self::assertInstanceOf(PreExecuteEvent::class, $events[0] ?? null);
        self::assertInstanceOf(PostExecuteEvent::class, $events[1] ?? null);
    }

    public function testLaunchJobWithChildrenEndedElsewhere(): void
    {
        $storage = new InMemoryJobExecutionStorage();
        $failed = self::failedElsewhere('123', 'parent');
        // The first child completes, then the root execution is marked as failed: the second child does not run
        $this->dispatcher->addListener(PostExecuteEvent::class, function (PostExecuteEvent $event) use (
            $storage,
            $failed
        ) {
            if ($event->getExecution()->getJobName() === 'first') {
                $storage->store($failed);
            }
        });
        $first = $this->createStub(JobInterface::class);
        $this->job->expects($this->never())
            ->method('execute');
        $parent = JobWithChildJobs::withAnonymousChildren(
            ['first' => $first, 'second' => $this->job],
            $storage,
            $this->clock,
            $this->dispatcher,
        );
        $executor = new JobExecutor(JobRegistry::fromJobArray(['parent' => $parent]), $storage, null, $this->clock);

        $execution = JobExecution::createRoot('123', 'parent', new InMemoryJobExecutionLogger($this->clock));
        $executor->execute($execution);

        self::assertSame(BatchStatus::Failed, $execution->getStatus());
        self::assertSame(BatchStatus::Completed, $execution->getChildExecution('first')?->getStatus());
        self::assertSame(BatchStatus::Failed, $execution->getChildExecution('second')?->getStatus());
        self::assertNotNull($execution->getChildExecution('second')?->getEndTime());
        self::assertSame($failed, $storage->retrieve('parent', '123'), 'What was stored is kept');
    }

    public function testLaunchChildJobEndedElsewhereWhileItRuns(): void
    {
        $storage = new InMemoryJobExecutionStorage();
        $ticker = new JobExecutionTicker($storage, $this->clock, 0);
        $failed = self::failedElsewhere('123', 'parent');
        $child = new class($storage, $ticker, $failed) implements JobInterface {
            public function __construct(
                private InMemoryJobExecutionStorage $storage,
                private JobExecutionTicker $ticker,
                private JobExecution $failed,
            ) {
            }

            public function execute(JobExecution $jobExecution): void
            {
                $this->storage->store($this->failed);
                $this->ticker->tick($jobExecution);
            }
        };
        $this->job->expects($this->never())
            ->method('execute');
        $parent = JobWithChildJobs::withAnonymousChildren(
            ['child' => $child, 'next' => $this->job],
            $storage,
            $this->clock,
            ticker: $ticker,
        );
        $executor = new JobExecutor(JobRegistry::fromJobArray(['parent' => $parent]), $storage, null, $this->clock);

        $execution = JobExecution::createRoot('123', 'parent', new InMemoryJobExecutionLogger($this->clock));
        $executor->execute($execution);

        self::assertSame(BatchStatus::Failed, $execution->getStatus());
        self::assertSame(BatchStatus::Failed, $execution->getChildExecution('child')?->getStatus());
        self::assertNull($execution->getChildExecution('next'), 'The following children are not created');
        self::assertSame($failed, $storage->retrieve('parent', '123'), 'What was stored is kept');
    }

    public function testLaunchJobNotExecutable(): void
    {
        $this->job->expects($this->never())
            ->method('execute');

        $execution = JobExecution::createRoot(
            '123',
            'test.job_executor',
            new InMemoryJobExecutionLogger($this->clock),
            BatchStatus::Completed
        );
        $this->executor->execute($execution);

        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString('WARNING: Job execution not allowed to be executed', $logs);
        self::assertStringNotContainsString('DEBUG: Starting job', $logs);
        $events = $this->dispatcher->getEvents();
        self::assertCount(0, $events);
    }

    private static function failedElsewhere(string $id, string $jobName): JobExecution
    {
        $logger = new InMemoryJobExecutionLogger(new FrozenClock(new DateTimeImmutable()));
        $failed = JobExecution::createRoot($id, $jobName, $logger, BatchStatus::Failed);
        $failed->addFailure(new Failure('Exception', 'The process is gone', 0), false);

        return $failed;
    }

    public static function errors(): \Generator
    {
        yield [new \Exception('Triggered for test purpose')];
        yield [new \DivisionByZeroError('Triggered for test purpose')];
    }
}
