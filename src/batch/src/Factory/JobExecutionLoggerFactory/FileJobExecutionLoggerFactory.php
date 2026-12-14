<?php

declare(strict_types=1);

namespace Yokai\Batch\Factory\JobExecutionLoggerFactory;

use Psr\Clock\ClockInterface;
use Yokai\Batch\Exception\FilesystemException;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Logger\File\FileJobExecutionLogger;
use Yokai\Batch\Logger\File\LogDirectory;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\JobExecutionLoggerInterface;

/**
 * A {@see JobExecutionLoggerFactoryInterface} implementation that writes logs to local files,
 * one {@see FileJobExecutionLogger} file per job execution, in a {@see LogDirectory}.
 *
 * The directory of a log file is created with the logger, which fails if the directory cannot be written:
 * a misconfigured directory is reported when the job is launched, not while it runs.
 */
final readonly class FileJobExecutionLoggerFactory implements JobExecutionLoggerFactoryInterface
{
    public function __construct(
        private LogDirectory $directory,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws InvalidArgumentException If the job execution id is too long to name a log file.
     * @throws FilesystemException      If the directory of the log file cannot be created or written.
     */
    public function create(string $jobExecutionId): JobExecutionLoggerInterface
    {
        $reference = $this->directory->referenceFor($jobExecutionId);
        $dir = \dirname($this->directory->pathOf($reference));
        if (!\is_dir($dir) && !@\mkdir($dir, 0777, true) && !\is_dir($dir)) {
            throw FilesystemException::cannotCreateDir($dir);
        }
        if (!\is_writable($dir)) {
            throw FilesystemException::cannotWriteDir($dir);
        }

        return new FileJobExecutionLogger($this->directory, $reference, $this->clock);
    }

    public function restore(string $logsReference): JobExecutionLoggerInterface
    {
        // Anything else than a file reference was created by another factory, for instance logs stored
        // by the in-memory logger before the application switched to this one:
        // keep these job executions readable and writable.
        if (!$this->directory->isReference($logsReference)) {
            return new InMemoryJobExecutionLogger($this->clock, $logsReference);
        }

        return new FileJobExecutionLogger($this->directory, $logsReference, $this->clock);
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
}
