<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\League\Flysystem\Scheduler;

use Closure;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemReader;
use Yokai\Batch\Bridge\League\Flysystem\FileFailure;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Parameters\JobParameterAccessorInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Trigger\Scheduler\ScheduledJob;
use Yokai\Batch\Trigger\Scheduler\SchedulerInterface;

/**
 * Watch for the existence of a location on a filesystem to trigger a job.
 */
final readonly class FileFoundScheduler implements SchedulerInterface
{
    public function __construct(
        private FilesystemReader $filesystem,
        private JobParameterAccessorInterface $location,
        private string $jobName,
        /**
         * @var array<string, mixed>|(Closure(JobExecution): array<string, mixed>)|null
         */
        private array|Closure|null $parameters = null,
        /**
         * @var string|(Closure(JobExecution): (string|null))|null
         */
        private string|Closure|null $executionId = null,
    ) {
    }

    public function get(JobExecution $execution): iterable
    {
        $location = $this->location->get($execution);
        if (!\is_string($location)) {
            throw UnexpectedValueException::type('string', $location);
        }

        try {
            if (!$this->filesystem->has($location)) {
                return [];
            }
        } catch (FilesystemException $exception) {
            FileFailure::add(
                $execution,
                $exception,
                'Unable to assert that location "{file}" exists on filesystem.',
                ['{file}' => $location],
            );

            return [];
        }

        $parameters = [];
        if (\is_array($this->parameters)) {
            $parameters = $this->parameters;
        } elseif (\is_callable($this->parameters)) {
            $parameters = ($this->parameters)($execution);
        }

        $id = null;
        if (\is_string($this->executionId)) {
            $id = $this->executionId;
        } elseif (\is_callable($this->executionId)) {
            $id = ($this->executionId)($execution);
        }

        return [new ScheduledJob($this->jobName, $parameters, $id)];
    }
}
