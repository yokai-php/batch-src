<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Yokai\Batch\Exception\CannotRemoveJobExecutionException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Storage\ListableJobExecutionStorageInterface;
use Yokai\Batch\Test\Storage\JobExecutionStorageTestTrait;

final class ArrayJobExecutionStorage implements ListableJobExecutionStorageInterface
{
    /**
     * @var array<string, array<string, JobExecution>>
     */
    private array $executions = [];

    public function store(JobExecution $execution): void
    {
        $this->executions[$execution->getJobName()][$execution->getId()] = $execution;
    }

    public function remove(JobExecution $execution): void
    {
        if (!isset($this->executions[$execution->getJobName()][$execution->getId()])) {
            throw new CannotRemoveJobExecutionException($execution->getJobName(), $execution->getId());
        }

        unset($this->executions[$execution->getJobName()][$execution->getId()]);
    }

    public function retrieve(string $jobName, string $executionId): JobExecution
    {
        return $this->executions[$jobName][$executionId]
            ?? throw new JobExecutionNotFoundException($jobName, $executionId);
    }

    public function list(string $jobName): iterable
    {
        return array_values($this->executions[$jobName] ?? []);
    }
}

final class ArrayJobExecutionStorageTest extends TestCase
{
    use JobExecutionStorageTestTrait;

    public function testStoreAndRetrieve(): void
    {
        $storage = new ArrayJobExecutionStorage();
        $storage->store($execution = JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));

        self::assertSame($execution, $storage->retrieve('export', '123'));
    }

    public function testRetrieveUnknownExecution(): void
    {
        $this->expectException(JobExecutionNotFoundException::class);

        (new ArrayJobExecutionStorage())->retrieve('export', '123');
    }

    public function testRemoveUnknownExecution(): void
    {
        $this->expectException(CannotRemoveJobExecutionException::class);

        (new ArrayJobExecutionStorage())->remove(
            JobExecution::createRoot('123', 'export', new NullJobExecutionLogger())
        );
    }

    public function testList(): void
    {
        $storage = new ArrayJobExecutionStorage();
        $storage->store(JobExecution::createRoot('123', 'export', new NullJobExecutionLogger()));
        $storage->store(JobExecution::createRoot('456', 'import', new NullJobExecutionLogger()));
        $storage->store(JobExecution::createRoot('789', 'export', new NullJobExecutionLogger()));

        self::assertExecutions([['export', '123'], ['export', '789']], $storage->list('export'));
        self::assertExecutions([], $storage->list('unknown'));
    }
}
