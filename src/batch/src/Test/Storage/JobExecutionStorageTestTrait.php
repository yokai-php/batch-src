<?php

declare(strict_types=1);

namespace Yokai\Batch\Test\Storage;

use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\Assert;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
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

    private static function stoppableExecution(string $jobName, string $id, BatchStatus $status): JobExecution
    {
        return JobExecution::createRoot($id, $jobName, new NullJobExecutionLogger(), $status);
    }
}
