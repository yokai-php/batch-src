<?php

declare(strict_types=1);

use Yokai\Batch\BatchStatus;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\Storage\SortDirection;

final class FailedExecutionsFinder
{
    public function __construct(
        private JobExecutionStorageInterface $storage,
    ) {
    }

    /**
     * @return iterable<JobExecution>
     */
    public function lastWeekFailures(string $jobName, int $page = 1): iterable
    {
        if (!$this->storage instanceof QueryableJobExecutionStorageInterface) {
            throw new LogicException('The configured job execution storage cannot be queried.');
        }

        $perPage = 20;
        $query = (new QueryBuilder())
            ->jobs([$jobName])
            ->statuses([BatchStatus::Failed])
            ->startTime(new DateTimeImmutable('-7 days'), null)
            ->sort(SortDirection::StartDesc)
            ->limit($perPage, ($page - 1) * $perPage)
            ->getQuery();

        return $this->storage->query($query);
    }
}
