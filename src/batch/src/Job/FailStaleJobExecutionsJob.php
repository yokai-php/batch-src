<?php

declare(strict_types=1);

namespace Yokai\Batch\Job;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Clock\ClockInterface;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\DefaultTimezone;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\Failure;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\ConditionalJobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\Storage\SortDirection;

/**
 * Mark as failed the job executions left running by a process that died: killed, out of memory, or stopped
 * with its container, for instance.
 *
 * A running job records a sign of life each time its progress is stored by the {@see JobExecutionTicker}:
 * the heartbeat of its root execution ({@see JobExecution::getHeartbeatAt()}), or its start time until then.
 * A root execution that is still running, and silent for longer than the threshold of its job, is considered dead:
 * it gets a failure telling that its process is gone, the Failed status and an end time,
 * and so do its child executions that are running, while those that are pending are marked as abandoned.
 *
 * The threshold must be longer than the longest silence of the job while it runs normally:
 * a job that never calls the ticker, or that waits a long time in a single call, needs a long one.
 * The threshold of a job is the one of the child execution that is running, if it has one,
 * or of its closest parent with a threshold, or the default one: as for the interval of the ticker.
 *
 * The job execution is stored only if it is still running, when the storage can decide it in the same operation
 * as the write ({@see ConditionalJobExecutionStorageInterface}): a process that ended it meanwhile was alive.
 *
 * Run this job periodically, with a crontab or a scheduler for instance.
 * Its summary tells how many job executions were "checked", silent for longer than the shortest threshold,
 * and how many "failed".
 */
final readonly class FailStaleJobExecutionsJob implements JobInterface
{
    /**
     * The name under which the bridges register this job.
     */
    public const JOB_NAME = 'yokai_batch.fail_stale_job_executions';

    /**
     * The threshold of the jobs that have no threshold of their own.
     */
    public const DEFAULT_THRESHOLD = '1 hour';

    /**
     * The number of executions read at once, while looking for the stale ones.
     */
    private const PAGE_SIZE = 100;

    private DateInterval $defaultThreshold;

    /**
     * @var array<string, DateInterval>
     */
    private array $thresholds;

    /**
     * @param string                $defaultThreshold The threshold of the jobs that are not in $thresholds,
     *                                                as a relative duration, like "1 hour".
     * @param array<string, string> $thresholds       The threshold of some jobs, by job name.
     *
     * @throws InvalidArgumentException If a threshold is not a positive relative duration.
     */
    public function __construct(
        private QueryableJobExecutionStorageInterface $storage,
        private ClockInterface $clock,
        string $defaultThreshold = self::DEFAULT_THRESHOLD,
        array $thresholds = [],
    ) {
        $this->defaultThreshold = self::threshold($defaultThreshold);
        $intervals = [];
        foreach ($thresholds as $jobName => $threshold) {
            $intervals[$jobName] = self::threshold($threshold, \sprintf('The threshold of job "%s"', $jobName));
        }
        $this->thresholds = $intervals;
    }

    /**
     * Parse a threshold: a positive relative duration, like "90 minutes" or "2 hours",
     * as understood by {@see DateInterval::createFromDateString()}.
     *
     * @throws InvalidArgumentException If the threshold is not a positive relative duration.
     */
    public static function threshold(string $threshold, string $subject = 'The threshold'): DateInterval
    {
        try {
            // Before PHP 8.3, an invalid duration returns false with a warning, since then it throws
            $interval = @DateInterval::createFromDateString($threshold);
        } catch (\Exception) {
            $interval = false;
        }

        if ($interval === false || !self::isPositive($interval)) {
            throw new InvalidArgumentException(
                \sprintf('%s must be a positive relative duration, like "2 hours", got "%s".', $subject, $threshold),
            );
        }

        return $interval;
    }

    /**
     * Whether the interval goes forward: no part goes back, one part at least goes forward,
     * and it can be subtracted from a date, as the job does.
     */
    private static function isPositive(DateInterval $interval): bool
    {
        $parts = [$interval->y, $interval->m, $interval->d, $interval->h, $interval->i, $interval->s, $interval->f];
        if ($interval->invert !== 0 || \min($parts) < 0 || \max($parts) === 0) {
            return false;
        }

        // Some intervals cannot be subtracted, those with weekdays for instance:
        // since PHP 8.3, it throws, before it warns and leaves the date unchanged
        $now = (new SystemClock())->now();

        try {
            return @$now->sub($interval) < $now;
        } catch (\Exception) {
            return false;
        }
    }

    public function execute(JobExecution $jobExecution): void
    {
        $now = DefaultTimezone::now($this->clock);
        $summary = $jobExecution->getSummary();
        $summary->set('checked', 0);
        $summary->set('failed', 0);

        foreach ($this->findSilentExecutions($now) as [$jobName, $id]) {
            if ($jobName === $jobExecution->getJobName() && $id === $jobExecution->getId()) {
                continue;
            }

            try {
                // Read again: the execution may have progressed, or ended, since it was found
                $execution = $this->storage->retrieve($jobName, $id);
            } catch (JobExecutionNotFoundException) {
                continue;
            }

            $lastSignOfLife = $execution->getHeartbeatAt() ?? $execution->getStartTime();
            if ($execution->getStatus() !== BatchStatus::Running || $lastSignOfLife === null) {
                continue;
            }

            $summary->increment('checked');
            if ($lastSignOfLife > $now->sub($this->getThreshold($execution))) {
                continue;
            }

            $this->fail($execution, $lastSignOfLife, $now);
            if (!$this->store($execution)) {
                // Its process ended it meanwhile: it was alive after all
                continue;
            }

            $summary->increment('failed');
            $jobExecution->getLogger()->warning(
                'Job execution failed, its process has stopped sending signs of life',
                ['job' => $jobName, 'id' => $id, 'lastSignOfLife' => $lastSignOfLife->format(DateTimeInterface::ATOM)],
            );
        }
    }

    /**
     * Store the failed execution, only if it is still running in the storage, when the storage can decide it
     * in the same operation as the write ({@see ConditionalJobExecutionStorageInterface}).
     * With another storage, a process that ends its job execution between the read and the write of this job
     * sees it replaced by the failed one.
     *
     * @return bool Whether the execution was stored.
     */
    private function store(JobExecution $execution): bool
    {
        if ($this->storage instanceof ConditionalJobExecutionStorageInterface) {
            return $this->storage->storeIfRunning($execution);
        }

        $this->storage->store($execution);

        return true;
    }

    /**
     * The root executions that are running, and silent for longer than the shortest threshold.
     * Only their job name and id are kept: they are all found before any is changed,
     * as an execution that is changed leaves the query, and would shift the following pages.
     *
     * @return list<array{string, string}>
     */
    private function findSilentExecutions(DateTimeImmutable $now): array
    {
        $silentSince = $now->sub($this->defaultThreshold);
        foreach ($this->thresholds as $threshold) {
            $silentSince = \max($silentSince, $now->sub($threshold));
        }

        $builder = (new QueryBuilder())
            ->statuses([BatchStatus::Running])
            ->heartbeat(null, $silentSince)
            ->sort(SortDirection::StartAsc);

        $found = [];
        $offset = 0;
        do {
            $count = 0;
            foreach ($this->storage->query($builder->limit(self::PAGE_SIZE, $offset)->getQuery()) as $execution) {
                $found[] = [$execution->getJobName(), $execution->getId()];
                $count++;
            }
            $offset += self::PAGE_SIZE;
        } while ($count === self::PAGE_SIZE);

        return $found;
    }

    /**
     * The threshold of the child execution that is running, or of its closest parent with a threshold,
     * or the default one.
     */
    private function getThreshold(JobExecution $rootExecution): DateInterval
    {
        $current = $rootExecution;
        while (null !== $running = $this->getRunningChild($current)) {
            $current = $running;
        }

        do {
            $threshold = $this->thresholds[$current->getJobName()] ?? null;
            if ($threshold !== null) {
                return $threshold;
            }
        } while (null !== $current = $current->getParentExecution());

        return $this->defaultThreshold;
    }

    private function getRunningChild(JobExecution $execution): JobExecution|null
    {
        foreach ($execution->getChildExecutions() as $child) {
            if ($child->getStatus() === BatchStatus::Running) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Fail a running execution, and its children: those running fail too, those pending are abandoned.
     */
    private function fail(JobExecution $execution, DateTimeInterface $lastSignOfLife, DateTimeImmutable $now): void
    {
        foreach ($execution->getChildExecutions() as $child) {
            if ($child->getStatus() === BatchStatus::Running) {
                $this->fail($child, $lastSignOfLife, $now);
            } elseif ($child->getStatus() === BatchStatus::Pending) {
                $child->setStatus(BatchStatus::Abandoned);
            }
        }

        $execution->addFailure(
            new Failure(
                self::class,
                'The process executing this job has sent no sign of life since {date}: it is considered gone.',
                0,
                ['{date}' => $lastSignOfLife->format(DateTimeInterface::ATOM)],
            ),
            // Not in its logs: it may not be stored, if its process ended it meanwhile
            log: false,
        );
        $execution->setStatus(BatchStatus::Failed);
        if ($execution->getEndTime() === null) {
            $execution->setEndTime($now);
        }
    }
}
