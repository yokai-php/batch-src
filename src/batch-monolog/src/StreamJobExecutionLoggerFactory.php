<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Monolog;

use Monolog\Formatter\FormatterInterface;
use Monolog\Processor\ProcessorInterface;
use Psr\Clock\ClockInterface;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\FileJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Logger\File\LogDirectory;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\JobExecutionLoggerInterface;

/**
 * A {@see JobExecutionLoggerFactoryInterface} implementation that writes logs to a file via Monolog's StreamHandler.
 *
 * Each job execution gets its own file named after the job execution id, in a {@see LogDirectory}.
 * Processors and an optional formatter allow the caller to customise the Monolog stack.
 *
 * Log files are named, read and deleted like the ones of {@see FileJobExecutionLoggerFactory}:
 * switching from one factory to the other keeps logs readable.
 */
final readonly class StreamJobExecutionLoggerFactory implements JobExecutionLoggerFactoryInterface
{
    /**
     * @param LogDirectory             $directory  Directory where log files are stored.
     * @param ClockInterface           $clock      Clock giving the date of every log record.
     * @param list<ProcessorInterface> $processors Monolog processors added to every logger instance.
     * @param FormatterInterface|null  $formatter  Optional Monolog formatter applied to the stream handler.
     */
    public function __construct(
        private LogDirectory $directory,
        private ClockInterface $clock,
        private array $processors = [],
        private FormatterInterface|null $formatter = null,
    ) {
    }

    /**
     * @throws InvalidArgumentException If the job execution id is too long to name a log file.
     */
    public function create(string $jobExecutionId): JobExecutionLoggerInterface
    {
        return $this->buildLogger($this->directory->referenceFor($jobExecutionId));
    }

    public function restore(string $logsReference): JobExecutionLoggerInterface
    {
        // Anything else than a file reference was created by another factory, for instance logs stored
        // by the in-memory logger before the application switched to this one:
        // keep these job executions readable and writable.
        if (!$this->directory->isReference($logsReference)) {
            return new InMemoryJobExecutionLogger($this->clock, $logsReference);
        }

        return $this->buildLogger($logsReference);
    }

    /**
     * Deletes the log file.
     * Subdirectories are kept, even when empty: removing them would race with the creation of another log file.
     */
    public function delete(string $logsReference): void
    {
        // Not a file reference: logs were stored by another factory, with the job execution.
        if (!$this->directory->isReference($logsReference)) {
            return;
        }

        $this->directory->delete($logsReference);
    }

    private function buildLogger(string $reference): StreamJobExecutionLogger
    {
        return new StreamJobExecutionLogger(
            directory: $this->directory,
            reference: $reference,
            clock: $this->clock,
            processors: $this->processors,
            formatter: $this->formatter,
        );
    }
}
