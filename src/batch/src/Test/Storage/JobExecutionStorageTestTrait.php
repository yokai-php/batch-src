<?php

declare(strict_types=1);

namespace Yokai\Batch\Test\Storage;

use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\Assert;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Failure;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\Storage\SortDirection;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

/**
 * Handy methods for JobExecution storage test classes.
 */
trait JobExecutionStorageTestTrait
{
    private static function assertExecutions(array $expectedCouples, iterable $executions): void
    {
        $expected = [];
        foreach ($expectedCouples as [$jobName, $executionId]) {
            $expected[] = $jobName . '/' . $executionId;
        }

        $actual = [];
        /** @var JobExecution $execution */
        foreach ($executions as $execution) {
            $actual[] = $execution->getJobName() . '/' . $execution->getId();
        }

        Assert::assertSame($expected, $actual);
    }

    /**
     * The contract of a {@see StoppableJobExecutionStorageInterface}, checked on an empty storage:
     * call it from a test of your storage, with the date of the requests, without fraction of second.
     * It stores job executions of the given job, with "running", "pending", "ended" and "other" ids.
     */
    private static function assertStopRequests(
        StoppableJobExecutionStorageInterface $storage,
        DateTimeImmutable $requestedAt,
        string $jobName = 'stoppable',
    ): void {
        $date = $requestedAt->format('Y-m-d H:i:s');
        $storage->store(self::stoppableExecution($jobName, 'running', BatchStatus::Running));
        $storage->store(self::stoppableExecution($jobName, 'pending', BatchStatus::Pending));
        $storage->store(self::stoppableExecution($jobName, 'ended', BatchStatus::Completed));
        $storage->store(self::stoppableExecution($jobName, 'other', BatchStatus::Running));
        Assert::assertFalse($storage->isStopRequested($jobName, 'running'));
        Assert::assertFalse($storage->isStopRequested($jobName, 'not_stored'), 'Not stored: no request');

        // A running execution is requested to stop
        Assert::assertFalse($storage->requestStop($jobName, 'running', $requestedAt));
        Assert::assertFalse($storage->requestStop($jobName, 'running', $requestedAt->add(new DateInterval('PT1H'))));
        Assert::assertTrue($storage->isStopRequested($jobName, 'running'));
        Assert::assertFalse($storage->isStopRequested($jobName, 'other'));
        $running = $storage->retrieve($jobName, 'running');
        Assert::assertSame(BatchStatus::Running, $running->getStatus());
        Assert::assertNull($running->getEndTime());
        Assert::assertSame(
            $date,
            $running->getStopRequestedAt()?->format('Y-m-d H:i:s'),
            'A request already recorded is kept, with its date',
        );

        // The process that runs the job stores the execution it has in memory, without the request
        $inMemory = self::stoppableExecution($jobName, 'running', BatchStatus::Running);
        $inMemory->getSummary()->set('write', 42);
        $storage->store($inMemory);
        Assert::assertTrue($storage->isStopRequested($jobName, 'running'), 'Storing an execution keeps the request');
        $running = $storage->retrieve($jobName, 'running');
        Assert::assertSame(42, $running->getSummary()->get('write'));
        Assert::assertSame($date, $running->getStopRequestedAt()?->format('Y-m-d H:i:s'));

        // A pending execution is stopped at once
        Assert::assertTrue($storage->requestStop($jobName, 'pending', $requestedAt));
        $pending = $storage->retrieve($jobName, 'pending');
        Assert::assertSame(BatchStatus::Stopped, $pending->getStatus());
        Assert::assertSame($date, $pending->getEndTime()?->format('Y-m-d H:i:s'));
        Assert::assertSame($date, $pending->getStopRequestedAt()?->format('Y-m-d H:i:s'));

        // An execution that has ended is not changed
        Assert::assertFalse($storage->requestStop($jobName, 'ended', $requestedAt));
        Assert::assertFalse($storage->isStopRequested($jobName, 'ended'));
        $ended = $storage->retrieve($jobName, 'ended');
        Assert::assertSame(BatchStatus::Completed, $ended->getStatus());
        Assert::assertNull($ended->getEndTime());

        $exception = null;

        try {
            $storage->requestStop($jobName, 'not_stored', $requestedAt);
        } catch (CannotStoreJobExecutionException $exception) {
        }
        Assert::assertNotNull($exception, 'A stop of an execution that is not stored cannot be requested');
    }

    /**
     * The contract of a storage that never stores back as pending or running a job execution that has ended,
     * checked on an empty storage: call it from a test of your storage.
     * It stores job executions of the given job, with "running" and "pending" ids.
     */
    private static function assertEndedExecutionsAreNotReopened(
        JobExecutionStorageInterface $storage,
        string $jobName = 'reopened',
    ): void {
        // Storing a running execution over a pending or running one is the usual life of a job execution
        $storage->store(self::stoppableExecution($jobName, 'running', BatchStatus::Pending));
        $storage->store(self::stoppableExecution($jobName, 'running', BatchStatus::Running));
        $storage->store(self::stoppableExecution($jobName, 'running', BatchStatus::Running));
        $storage->store(self::stoppableExecution($jobName, 'pending', BatchStatus::Pending));

        // Another process ends them: it marks one as failed, and stops the other before it starts
        $failed = self::stoppableExecution($jobName, 'running', BatchStatus::Failed);
        $failed->addFailure(new Failure('Exception', 'The process is gone', 0), false);
        $storage->store($failed);
        $storage->store(self::stoppableExecution($jobName, 'pending', BatchStatus::Stopped));

        // The processes that run them store the executions they have in memory
        foreach (['running' => BatchStatus::Failed, 'pending' => BatchStatus::Stopped] as $id => $status) {
            foreach ([BatchStatus::Running, BatchStatus::Pending] as $inMemory) {
                $exception = null;

                try {
                    $storage->store(self::stoppableExecution($jobName, $id, $inMemory));
                } catch (JobExecutionAlreadyFinishedException $exception) {
                }
                Assert::assertNotNull(
                    $exception,
                    'An execution that has ended is not stored back as ' . $inMemory->name
                );
                Assert::assertSame($status, $exception->getStatus(), 'The exception tells the status stored');
                Assert::assertSame($status, $storage->retrieve($jobName, $id)->getStatus());
            }
        }
        Assert::assertCount(1, $storage->retrieve($jobName, 'running')->getFailures(), 'The failure is kept');

        // An execution that has ended replaces one that has ended: the process that ran it knows better
        $storage->store(self::stoppableExecution($jobName, 'running', BatchStatus::Completed));
        Assert::assertSame(BatchStatus::Completed, $storage->retrieve($jobName, 'running')->getStatus());
    }

    /**
     * The contract of the heartbeat criterion of a {@see QueryableJobExecutionStorageInterface}, checked on a storage
     * that has no execution of the given job: call it from a test of your storage, with a date without fraction
     * of second. It stores job executions of the given job, with "beating", "started" and "pending" ids:
     * "beating" started at $date, with a heartbeat 1 hour later, and "started" 30 minutes after $date, without one.
     */
    private static function assertQueriesByHeartbeat(
        QueryableJobExecutionStorageInterface $storage,
        DateTimeImmutable $date,
        string $jobName = 'heartbeat',
    ): void {
        $at = static fn(string $interval): DateTimeImmutable => $date->add(new DateInterval($interval));
        $beating = self::stoppableExecution($jobName, 'beating', BatchStatus::Running);
        $beating->setStartTime($date);
        $beating->setHeartbeatAt($at('PT1H'));
        $storage->store($beating);
        $started = self::stoppableExecution($jobName, 'started', BatchStatus::Running);
        $started->setStartTime($at('PT30M'));
        $storage->store($started);
        $storage->store(self::stoppableExecution($jobName, 'pending', BatchStatus::Pending));

        $query = static fn(DateTimeImmutable|null $from, DateTimeImmutable|null $to) => $storage->query(
            (new QueryBuilder())
                ->jobs([$jobName])
                ->heartbeat($from, $to)
                ->sort(SortDirection::StartAsc)
                ->getQuery(),
        );

        self::assertExecutions([[$jobName, 'started']], $query(null, $at('PT45M')));
        self::assertExecutions([[$jobName, 'beating']], $query($at('PT45M'), null));
        self::assertExecutions(
            [[$jobName, 'beating'], [$jobName, 'started']],
            $query($at('PT30M'), $at('PT1H')),
        );
        self::assertExecutions([], $query($at('PT1H1S'), null));
        Assert::assertSame(
            $at('PT1H')->format('Y-m-d H:i:s'),
            $storage->retrieve($jobName, 'beating')->getHeartbeatAt()?->format('Y-m-d H:i:s'),
            'The heartbeat is stored',
        );
    }

    private static function stoppableExecution(string $jobName, string $id, BatchStatus $status): JobExecution
    {
        return JobExecution::createRoot($id, $jobName, new NullJobExecutionLogger(), $status);
    }
}
