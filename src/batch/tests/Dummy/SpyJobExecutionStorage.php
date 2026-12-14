<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Dummy;

use Closure;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/**
 * A storage that keeps a snapshot of each execution stored, and not the execution itself.
 */
final class SpyJobExecutionStorage implements JobExecutionStorageInterface
{
    /**
     * @var list<mixed>
     */
    private array $stored = [];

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
}
