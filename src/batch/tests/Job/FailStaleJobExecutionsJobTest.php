<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Storage\ConditionalJobExecutionStorageInterface;
use Yokai\Batch\Storage\Query;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;

final class FailStaleJobExecutionsJobTest extends TestCase
{
    private FrozenClock $clock;
    private InMemoryJobExecutionStorage $storage;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-12 12:00:00+00:00'));
        $this->storage = new InMemoryJobExecutionStorage();
    }

    public function testFailsAJobExecutionSilentForLongerThanTheThreshold(): void
    {
        $stale = $this->running('import', '1', heartbeat: '10:59:59');
        $stale->addChildExecution($running = $stale->createChildExecution('running'));
        $running->setStatus(BatchStatus::Running);
        $running->addChildExecution($grandChild = $running->createChildExecution('grand-child'));
        $grandChild->setStatus(BatchStatus::Running);
        $running->addChildExecution($pending = $running->createChildExecution('pending'));
        $stale->addChildExecution($completed = $stale->createChildExecution('completed'));
        $completed->setStatus(BatchStatus::Completed);
        $completed->setEndTime(new DateTimeImmutable('2026-12-12 10:30:00+00:00'));
        $stale->addChildExecution($next = $stale->createChildExecution('next'));
        $alive = $this->running('import', '2', heartbeat: '11:00:01');

        $execution = $this->execute(new FailStaleJobExecutionsJob($this->storage, $this->clock));

        $end = new DateTimeImmutable('2026-12-12 12:00:00+00:00');
        $message = 'The process executing this job has sent no sign of life since 2026-12-12T10:59:59+00:00: it is considered gone.';
        foreach ([$stale, $running, $grandChild] as $failed) {
            self::assertSame(BatchStatus::Failed, $failed->getStatus(), $failed->getJobName());
            self::assertEquals($end, $failed->getEndTime(), $failed->getJobName());
            self::assertCount(1, $failed->getFailures(), $failed->getJobName());
            self::assertSame($message, (string)$failed->getFailures()[0]);
            self::assertSame(FailStaleJobExecutionsJob::class, $failed->getFailures()[0]->getClass());
        }
        self::assertSame(BatchStatus::Abandoned, $pending->getStatus());
        self::assertSame(BatchStatus::Abandoned, $next->getStatus());
        self::assertSame(BatchStatus::Completed, $completed->getStatus());
        self::assertSame([], $completed->getFailures());
        self::assertEquals(new DateTimeImmutable('2026-12-12 10:30:00+00:00'), $completed->getEndTime());
        self::assertSame(BatchStatus::Running, $alive->getStatus());
        self::assertSame([], $alive->getFailures());

        self::assertSame(['checked' => 1, 'failed' => 1], $execution->getSummary()->all());
        self::assertStringContainsString(
            'WARNING: Job execution failed, its process has stopped sending signs of life '
            . '{"job":"import","id":"1","lastSignOfLife":"2026-12-12T10:59:59+00:00"}',
            $execution->getLogger()->getLogsContent(),
        );
        self::assertStringNotContainsString($message, $stale->getLogger()->getLogsContent(), 'Maybe not stored');
    }

    public function testTheStartTimeIsTheFirstSignOfLife(): void
    {
        $stale = $this->running('import', '1', start: '10:59:59');
        $alive = $this->running('import', '2', start: '11:00:01');

        $this->execute(new FailStaleJobExecutionsJob($this->storage, $this->clock));

        self::assertSame(BatchStatus::Failed, $stale->getStatus());
        self::assertSame(BatchStatus::Running, $alive->getStatus());
    }

    public function testLeavesTheJobExecutionsThatAreNotRunning(): void
    {
        $pending = $this->stored('import', '1', BatchStatus::Pending);
        $completed = $this->stored('import', '2', BatchStatus::Completed);
        $completed->setStartTime(new DateTimeImmutable('2026-12-12 08:00:00+00:00'));

        $execution = $this->execute(new FailStaleJobExecutionsJob($this->storage, $this->clock));

        self::assertSame(BatchStatus::Pending, $pending->getStatus());
        self::assertSame(BatchStatus::Completed, $completed->getStatus());
        self::assertSame(['checked' => 0, 'failed' => 0], $execution->getSummary()->all());
    }

    public function testThresholdPerJob(): void
    {
        $import = $this->running('import', '1', heartbeat: '10:00:00');
        $export = $this->running('export', '2', heartbeat: '10:00:00');
        $quick = $this->running('quick', '3', heartbeat: '11:50:00');
        $other = $this->running('other', '4', heartbeat: '11:50:00');

        $execution = $this->execute(
            new FailStaleJobExecutionsJob(
                $this->storage,
                $this->clock,
                '1 hour',
                ['import' => '3 hours', 'quick' => '5 minutes'],
            ),
        );

        self::assertSame(BatchStatus::Running, $import->getStatus(), 'Silent for 2 hours, its threshold is 3 hours');
        self::assertSame(
            BatchStatus::Failed,
            $export->getStatus(),
            'Silent for 2 hours, the default threshold is 1 hour'
        );
        self::assertSame(BatchStatus::Failed, $quick->getStatus(), 'Silent for 10 minutes, its threshold is 5 minutes');
        self::assertSame(
            BatchStatus::Running,
            $other->getStatus(),
            'Silent for 10 minutes, the default threshold is 1 hour'
        );
        // Every execution silent for longer than the shortest threshold is checked against its own threshold
        self::assertSame(['checked' => 4, 'failed' => 2], $execution->getSummary()->all());
    }

    public function testTheThresholdIsTheOneOfTheChildThatIsRunningOrOfItsClosestParent(): void
    {
        $job = new FailStaleJobExecutionsJob($this->storage, $this->clock, '1 hour', ['slow' => '3 hours']);

        // The running child has a threshold of its own
        $slow = $this->running('nightly', '1', heartbeat: '10:00:00');
        $slow->addChildExecution($done = $slow->createChildExecution('done'));
        $done->setStatus(BatchStatus::Completed);
        $slow->addChildExecution($child = $slow->createChildExecution('slow'));
        $child->setStatus(BatchStatus::Running);

        // The running grand child has none, its parent has one
        $deep = $this->running('nightly', '2', heartbeat: '10:00:00');
        $deep->addChildExecution($child = $deep->createChildExecution('slow'));
        $child->setStatus(BatchStatus::Running);
        $child->addChildExecution($grandChild = $child->createChildExecution('step'));
        $grandChild->setStatus(BatchStatus::Running);

        // The running child has none, neither has the root: the default one
        $quick = $this->running('nightly', '3', heartbeat: '10:00:00');
        $quick->addChildExecution($child = $quick->createChildExecution('quick'));
        $child->setStatus(BatchStatus::Running);

        // The child with a threshold has completed: the next one runs, with the default threshold
        $after = $this->running('nightly', '4', heartbeat: '10:00:00');
        $after->addChildExecution($child = $after->createChildExecution('slow'));
        $child->setStatus(BatchStatus::Completed);
        $after->addChildExecution($child = $after->createChildExecution('quick'));
        $child->setStatus(BatchStatus::Running);

        $this->execute($job);

        self::assertSame(BatchStatus::Running, $slow->getStatus());
        self::assertSame(BatchStatus::Running, $deep->getStatus());
        self::assertSame(BatchStatus::Failed, $quick->getStatus());
        self::assertSame(BatchStatus::Failed, $after->getStatus());
    }

    public function testThresholdOfARootExecution(): void
    {
        $root = $this->running('slow', '1', heartbeat: '10:00:00');
        $root->addChildExecution($child = $root->createChildExecution('step'));
        $child->setStatus(BatchStatus::Running);

        $this->execute(new FailStaleJobExecutionsJob($this->storage, $this->clock, '1 hour', ['slow' => '3 hours']));

        self::assertSame(BatchStatus::Running, $root->getStatus());
    }

    public function testFindsEveryStaleJobExecution(): void
    {
        $executions = [];
        for ($id = 1; $id <= 250; $id++) {
            $executions[] = $this->running('import', (string)$id, heartbeat: '10:00:00');
        }

        $execution = $this->execute(new FailStaleJobExecutionsJob($this->storage, $this->clock));

        foreach ($executions as $stale) {
            self::assertSame(BatchStatus::Failed, $stale->getStatus());
        }
        self::assertSame(['checked' => 250, 'failed' => 250], $execution->getSummary()->all());
    }

    public function testNeverFailsItsOwnExecution(): void
    {
        $job = new FailStaleJobExecutionsJob($this->storage, $this->clock);
        $own = $this->running(FailStaleJobExecutionsJob::JOB_NAME, 'own', start: '08:00:00');

        $job->execute($own);

        self::assertSame(BatchStatus::Running, $own->getStatus());
        self::assertSame(['checked' => 0, 'failed' => 0], $own->getSummary()->all());
    }

    public function testReadsEachJobExecutionAgainBeforeFailingIt(): void
    {
        $this->running('import', 'removed', heartbeat: '10:00:00');
        $this->running('import', 'ended', heartbeat: '10:00:00');
        $this->running('import', 'beating', heartbeat: '10:00:00');
        $this->running('import', 'stale', heartbeat: '10:00:00');

        // Meanwhile, another process removed an execution, the process of another one ended it,
        // and the process of another one stored its progress: it is alive
        $ended = $this->execution('import', 'ended', BatchStatus::Completed);
        $beating = $this->execution('import', 'beating', BatchStatus::Running);
        $beating->setStartTime(new DateTimeImmutable('2026-12-12 10:00:00+00:00'));
        $beating->setHeartbeatAt(new DateTimeImmutable('2026-12-12 11:59:00+00:00'));
        $storage = new class($this->storage, ['ended' => $ended, 'beating' => $beating]) implements QueryableJobExecutionStorageInterface {
            /**
             * @param array<string, JobExecution> $current
             */
            public function __construct(
                private InMemoryJobExecutionStorage $storage,
                private array $current,
            ) {
            }

            public function store(JobExecution $execution): void
            {
                $this->storage->store($execution);
            }

            public function remove(JobExecution $execution): void
            {
                $this->storage->remove($execution);
            }

            public function retrieve(string $jobName, string $executionId): JobExecution
            {
                if ($executionId === 'removed') {
                    throw new JobExecutionNotFoundException($jobName, $executionId);
                }

                return $this->current[$executionId] ?? $this->storage->retrieve($jobName, $executionId);
            }

            public function list(string $jobName): iterable
            {
                return $this->storage->list($jobName);
            }

            public function query(Query $query): iterable
            {
                return $this->storage->query($query);
            }

            public function overview(Query $query): iterable
            {
                return $this->storage->overview($query);
            }

            public function count(Query $query): int
            {
                return $this->storage->count($query);
            }

            public function purge(Query $query): void
            {
                $this->storage->purge($query);
            }
        };

        $execution = $this->execute(new FailStaleJobExecutionsJob($storage, $this->clock));

        self::assertSame(BatchStatus::Completed, $ended->getStatus());
        self::assertSame(BatchStatus::Running, $beating->getStatus());
        self::assertSame(BatchStatus::Failed, $this->storage->retrieve('import', 'stale')->getStatus());
        self::assertSame(['checked' => 2, 'failed' => 1], $execution->getSummary()->all());
    }

    public function testLeavesAJobExecutionThatItsProcessEndsMeanwhile(): void
    {
        $this->running('import', 'ending', heartbeat: '10:00:00');
        // The process ends its job execution right after the job read it: it was alive after all
        $storage = new class($this->storage, $this->clock) implements
            QueryableJobExecutionStorageInterface,
            ConditionalJobExecutionStorageInterface {
            public function __construct(
                private InMemoryJobExecutionStorage $storage,
                private FrozenClock $clock,
            ) {
            }

            public function store(JobExecution $execution): void
            {
                $this->storage->store($execution);
            }

            public function storeIfRunning(JobExecution $execution): bool
            {
                return $this->storage->storeIfRunning($execution);
            }

            public function remove(JobExecution $execution): void
            {
                $this->storage->remove($execution);
            }

            public function retrieve(string $jobName, string $executionId): JobExecution
            {
                $logger = new InMemoryJobExecutionLogger($this->clock);
                $read = JobExecution::createRoot($executionId, $jobName, $logger, BatchStatus::Running);
                $read->setStartTime(new DateTimeImmutable('2026-12-12 08:00:00+00:00'));
                $read->setHeartbeatAt(new DateTimeImmutable('2026-12-12 10:00:00+00:00'));
                $this->storage->store(
                    JobExecution::createRoot($executionId, $jobName, $logger, BatchStatus::Completed)
                );

                return $read;
            }

            public function list(string $jobName): iterable
            {
                return $this->storage->list($jobName);
            }

            public function query(Query $query): iterable
            {
                return $this->storage->query($query);
            }

            public function overview(Query $query): iterable
            {
                return $this->storage->overview($query);
            }

            public function count(Query $query): int
            {
                return $this->storage->count($query);
            }

            public function purge(Query $query): void
            {
                $this->storage->purge($query);
            }
        };

        $execution = $this->execute(new FailStaleJobExecutionsJob($storage, $this->clock));

        $stored = $this->storage->retrieve('import', 'ending');
        self::assertSame(BatchStatus::Completed, $stored->getStatus());
        self::assertSame([], $stored->getFailures());
        self::assertSame(['checked' => 1, 'failed' => 0], $execution->getSummary()->all());
        self::assertStringNotContainsString('WARNING', $execution->getLogger()->getLogsContent());
    }

    #[DataProvider('invalidThresholds')]
    public function testInvalidThreshold(string $default, array $thresholds, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new FailStaleJobExecutionsJob($this->storage, $this->clock, $default, $thresholds);
    }

    public static function invalidThresholds(): \Generator
    {
        yield 'Not a duration' => [
            'soon',
            [],
            'The threshold must be a positive relative duration, like "2 hours", got "soon".',
        ];
        yield 'Zero' => [
            '0 seconds',
            [],
            'The threshold must be a positive relative duration, like "2 hours", got "0 seconds".',
        ];
        yield 'Negative' => [
            '-1 hour',
            [],
            'The threshold must be a positive relative duration, like "2 hours", got "-1 hour".',
        ];
        yield 'Back in time' => [
            '1 hour ago',
            [],
            'The threshold must be a positive relative duration, like "2 hours", got "1 hour ago".',
        ];
        yield 'Partly back in time' => [
            '1 day -1 hour',
            [],
            'The threshold must be a positive relative duration, like "2 hours", got "1 day -1 hour".',
        ];
        yield 'Weekdays, that cannot be subtracted' => [
            '1 day +2 weekdays',
            [],
            'The threshold must be a positive relative duration, like "2 hours", got "1 day +2 weekdays".',
        ];
        yield 'Per job' => [
            '1 hour',
            ['import' => 'never'],
            'The threshold of job "import" must be a positive relative duration, like "2 hours", got "never".',
        ];
    }

    public function testThreshold(): void
    {
        $origin = new DateTimeImmutable('2026-12-12 12:00:00+00:00');

        self::assertEquals(
            new DateTimeImmutable('2026-12-12 10:30:00+00:00'),
            $origin->sub(FailStaleJobExecutionsJob::threshold('90 minutes')),
        );
        self::assertEquals(
            new DateTimeImmutable('2026-12-10 12:00:00+00:00'),
            $origin->sub(FailStaleJobExecutionsJob::threshold('2 days')),
        );
    }

    private function execute(FailStaleJobExecutionsJob $job): JobExecution
    {
        $execution = $this->execution(FailStaleJobExecutionsJob::JOB_NAME, 'detector', BatchStatus::Running);
        $job->execute($execution);

        return $execution;
    }

    /**
     * A running execution, stored, that started at $start, or at 08:00, and whose heartbeat is $heartbeat, if any.
     */
    private function running(
        string $jobName,
        string $id,
        string $start = '08:00:00',
        string|null $heartbeat = null
    ): JobExecution {
        $execution = $this->stored($jobName, $id, BatchStatus::Running);
        $execution->setStartTime(new DateTimeImmutable('2026-12-12 ' . $start . '+00:00'));
        if ($heartbeat !== null) {
            $execution->setHeartbeatAt(new DateTimeImmutable('2026-12-12 ' . $heartbeat . '+00:00'));
        }

        return $execution;
    }

    private function stored(string $jobName, string $id, BatchStatus $status): JobExecution
    {
        $execution = $this->execution($jobName, $id, $status);
        $this->storage->store($execution);

        return $execution;
    }

    private function execution(string $jobName, string $id, BatchStatus $status): JobExecution
    {
        return JobExecution::createRoot($id, $jobName, new InMemoryJobExecutionLogger($this->clock), $status);
    }
}
