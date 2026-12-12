<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Dummy;

use Closure;
use DateTimeInterface;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

/**
 * A storage that keeps a snapshot of each execution stored, and not the execution itself.
 * A stop requested is for every execution, and each check of the request is counted.
 */
final class SpyJobExecutionStorage implements StoppableJobExecutionStorageInterface
{
    /**
     * @var list<mixed>
     */
    private array $stored = [];

    private bool $stopRequested = false;

    private int $stopChecks = 0;

    /**
     * @param Closure(JobExecution): mixed $snapshot What to keep of each execution stored.
     */
    public function __construct(
        private readonly Closure $snapshot,
    ) {
    }

    public function store(JobExecution $execution): void
    {
        $this->stored[] = ($this->snapshot)($execution);
    }

    public function remove(JobExecution $execution): void
    {
    }

    public function requestStop(string $jobName, string $executionId, DateTimeInterface $requestedAt): bool
    {
        $this->stopRequested = true;

        return false;
    }

    public function isStopRequested(string $jobName, string $executionId): bool
    {
        $this->stopChecks++;

        return $this->stopRequested;
    }

    public function retrieve(string $jobName, string $executionId): JobExecution
    {
        throw new JobExecutionNotFoundException($jobName, $executionId);
    }

    /**
     * @return list<mixed> The snapshot of each execution stored, in order.
     */
    public function getStored(): array
    {
        return $this->stored;
    }

    /**
     * @return int How many times the stop request was checked.
     */
    public function getStopChecks(): int
    {
        return $this->stopChecks;
    }
}
