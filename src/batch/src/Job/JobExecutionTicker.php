<?php

declare(strict_types=1);

namespace Yokai\Batch\Job;

use DateTimeInterface;
use Psr\Clock\ClockInterface;
use WeakMap;
use Yokai\Batch\Clock\DefaultTimezone;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Exception\JobExecutionStoppedException;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

/**
 * Store the progress of a running job, at most once per interval of time.
 *
 * A job calls {@see JobExecutionTicker::tick()} each time it has progressed, for instance after each batch of items.
 * The root execution is stored only if the interval has elapsed since it was last stored by this service,
 * so the cost of storing does not grow with the number of calls.
 * The {@see ItemJob} and the {@see JobWithChildJobs} call it, and so should a job of yours that runs for a while.
 *
 * The interval is the one of the job, or of its closest parent with an interval, or the default one.
 * An interval of 0 stores the execution on each call.
 *
 * Each time it stores the root execution, it also checks whether a stop was requested, if the storage keeps
 * the stop requests ({@see StoppableJobExecutionStorageInterface}): if so, {@see JobExecutionTicker::tick()} throws
 * a {@see JobExecutionStoppedException}, that the job lets through, after releasing what it holds.
 * A call to {@see JobExecutionTicker::tick()} is a point where the job can stop safely.
 *
 * Each time it stores the root execution, it records a sign of life of the process that runs the job,
 * the heartbeat of the root execution ({@see JobExecution::getHeartbeatAt()}): a job execution whose process died
 * stops recording it, and the {@see FailStaleJobExecutionsJob} marks it as failed, once silent for long enough.
 * If the job execution has ended meanwhile, in another process, the storage throws
 * a {@see JobExecutionAlreadyFinishedException}, that the job lets through, after releasing what it holds.
 */
final class JobExecutionTicker
{
    /**
     * The interval of the jobs that have no interval of their own, in seconds.
     */
    public const DEFAULT_INTERVAL = 5;

    /**
     * When each root execution was last stored, as a unix timestamp with microseconds.
     * Weak keys: the executions are not retained, their time is forgotten with them.
     *
     * @var WeakMap<JobExecution, float>
     */
    private WeakMap $lastStored;

    /**
     * @param int|float $defaultInterval The interval of the jobs that are not in $intervals, in seconds.
     * @param array<string, int|float> $intervals The interval of some jobs, by job name, in seconds.
     *
     * @throws InvalidArgumentException If an interval is negative, or not finite.
     */
    public function __construct(
        private readonly JobExecutionStorageInterface $executionStorage,
        private readonly ClockInterface $clock,
        private readonly int|float $defaultInterval = self::DEFAULT_INTERVAL,
        private readonly array $intervals = [],
    ) {
        self::checkInterval($defaultInterval, 'The interval');
        foreach ($intervals as $jobName => $interval) {
            self::checkInterval($interval, \sprintf('The interval of job "%s"', $jobName));
        }

        $this->lastStored = new WeakMap();
    }

    /**
     * Store the root execution of this execution, if the interval of the job has elapsed since it was last stored.
     * The time is counted from the start of the root execution, until this service stores it for the first time.
     * If the clock went back in time since then, the root execution is stored, and the time is counted from now.
     * Once stored, if a stop of the root execution was requested, the job is stopped.
     * The heartbeat of the root execution is set to now each time it is stored, and only then.
     *
     * @param bool $force     Store the root execution, whatever the time elapsed since it was last stored.
     *                        It does not mean that the job ends: a job can force a store at any step that must be
     *                        visible, and the {@see ItemJob} forces one after its last batch.
     * @param bool $stoppable Whether the job can stop at this point, if a stop was requested.
     *                        Give false when the job has nothing left to do, as the {@see ItemJob} after its last
     *                        batch: a job that did all its work completes, even if a stop was requested meanwhile.
     *
     * @throws JobExecutionStoppedException If the job can stop at this point, and a stop was requested.
     * @throws JobExecutionAlreadyFinishedException If the root execution has ended in the storage, in another process.
     */
    public function tick(JobExecution $execution, bool $force = false, bool $stoppable = true): void
    {
        $rootExecution = $execution->getRootExecution();
        $date = DefaultTimezone::now($this->clock);
        $now = $this->timestamp($date);
        $startTime = $rootExecution->getStartTime();
        $lastStored = $this->lastStored[$rootExecution] ??= $startTime !== null ? $this->timestamp($startTime) : $now;

        $elapsed = $now - $lastStored;
        if (!$force && $elapsed >= 0 && $elapsed < $this->getInterval($execution)) {
            return;
        }

        // The progress and the sign of life of the process are stored together, in one write
        $rootExecution->setHeartbeatAt($date);
        $this->executionStorage->store($rootExecution);
        $this->lastStored[$rootExecution] = $now;

        // The progress was stored: the job can stop here, the stop request costs one read per interval
        if ($stoppable && $this->isStopRequested($rootExecution)) {
            throw new JobExecutionStoppedException($execution);
        }
    }

    /**
     * Whether a stop of the root execution of this execution was requested, read from the storage now,
     * whatever the interval: false if the storage does not keep the stop requests.
     * For a job that has a point to stop safely, less often than it calls {@see JobExecutionTicker::tick()},
     * like the {@see JobWithChildJobs} between two children.
     */
    public function isStopRequested(JobExecution $execution): bool
    {
        if (!$this->executionStorage instanceof StoppableJobExecutionStorageInterface) {
            return false;
        }

        $rootExecution = $execution->getRootExecution();

        return $this->executionStorage->isStopRequested($rootExecution->getJobName(), $rootExecution->getId());
    }

    /**
     * The interval of a job, in seconds: its own, or the one of its closest parent with an interval,
     * or the default one.
     */
    private function getInterval(JobExecution $execution): int|float
    {
        $current = $execution;
        do {
            $interval = $this->intervals[$current->getJobName()] ?? null;
            if ($interval !== null) {
                return $interval;
            }
        } while (null !== $current = $current->getParentExecution());

        return $this->defaultInterval;
    }

    /**
     * @throws InvalidArgumentException If the interval is negative, or not finite.
     */
    private static function checkInterval(int|float $interval, string $subject): void
    {
        if (!\is_finite((float)$interval) || $interval < 0) {
            // Since PHP 8.5, converting NAN to a string triggers a warning
            $formatted = \is_nan((float)$interval) ? 'NAN' : (string)$interval;

            throw new InvalidArgumentException(
                \sprintf('%s must be a finite number of seconds, positive or 0, got %s.', $subject, $formatted),
            );
        }
    }

    private function timestamp(DateTimeInterface $date): float
    {
        return (float)$date->format('U.u');
    }
}
