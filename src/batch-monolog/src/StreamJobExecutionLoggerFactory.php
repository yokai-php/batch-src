<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Monolog;

use Monolog\Formatter\FormatterInterface;
use Monolog\Processor\ProcessorInterface;
use Psr\Clock\ClockInterface;
use Yokai\Batch\Exception\CannotDeleteLogsException;
use Yokai\Batch\Exception\FilesystemException;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\JobExecutionLoggerInterface;

/**
 * A {@see JobExecutionLoggerFactoryInterface} implementation that writes logs to a file via Monolog's StreamHandler.
 *
 * Each job execution gets its own file named after the job execution id.
 * Processors and an optional formatter allow the caller to customise the Monolog stack.
 *
 * The reference of the logs is the path of the file, relative to the directory, with "/" as separator.
 */
final readonly class StreamJobExecutionLoggerFactory implements JobExecutionLoggerFactoryInterface
{
    /**
     * Subdirectory names are taken from this hash of the job execution id.
     */
    private const HASH_ALGORITHM = 'xxh128';
    private const HASH_LENGTH = 32;

    private const EXTENSION = '.log';

    /**
     * @param string                   $directory         Directory where log files are stored.
     * @param ClockInterface           $clock             Clock giving the date of every log record.
     * @param list<ProcessorInterface> $processors        Monolog processors added to every logger instance.
     * @param FormatterInterface|null  $formatter         Optional Monolog formatter applied to the stream handler.
     * @param int                      $subDirectories    Number of subdirectory levels (0 stores all files flat in the directory).
     * @param int                      $charsPerDirectory Number of characters in each subdirectory name.
     */
    public function __construct(
        private string $directory,
        private ClockInterface $clock,
        private array $processors = [],
        private FormatterInterface|null $formatter = null,
        private int $subDirectories = 0,
        private int $charsPerDirectory = 2,
    ) {
        if ($subDirectories < 0) {
            throw new InvalidArgumentException(
                \sprintf('%s $subDirectories argument must be a positive integer or 0.', __METHOD__),
            );
        }
        if ($subDirectories > 0 && $charsPerDirectory <= 0) {
            throw new InvalidArgumentException(
                \sprintf('%s $charsPerDirectory argument must be a positive integer.', __METHOD__),
            );
        }
        if ($subDirectories * $charsPerDirectory > self::HASH_LENGTH) {
            throw new InvalidArgumentException(
                \sprintf(
                    '%s $subDirectories * $charsPerDirectory must not exceed %d.',
                    __METHOD__,
                    self::HASH_LENGTH,
                ),
            );
        }
    }

    public function create(string $jobExecutionId): JobExecutionLoggerInterface
    {
        $subdir = $this->subdir($jobExecutionId);
        $reference = ($subdir !== '' ? $subdir . '/' : '') . $jobExecutionId . self::EXTENSION;
        // A reference restore() and delete() would refuse: the file would never be read back nor deleted.
        if (!$this->isFileReference($reference)) {
            throw new InvalidArgumentException(
                \sprintf('Job execution id "%s" cannot be used as a log file name.', $jobExecutionId),
            );
        }

        return $this->buildLogger($reference);
    }

    public function restore(string $logsReference): JobExecutionLoggerInterface
    {
        // Anything else than a file reference was created by another factory, for instance logs stored
        // by the in-memory logger before the application switched to this one:
        // keep these job executions readable and writable.
        if (!$this->isFileReference($logsReference)) {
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
        if (!$this->isFileReference($logsReference)) {
            return;
        }

        $path = $this->directory . \DIRECTORY_SEPARATOR . $logsReference;
        if (@\unlink($path) || !\file_exists($path)) {
            return;
        }

        throw new CannotDeleteLogsException($logsReference, FilesystemException::cannotRemoveFile($path));
    }

    /**
     * Whether a logs reference designates a file of this factory.
     * References created by this factory are always relative paths to a ".log" file, with "/" as separator.
     * A reference is read from the storage of job executions: it is refused if it could designate a file
     * outside the directory, so a modified job execution cannot make this factory read or delete another file.
     */
    private function isFileReference(string $reference): bool
    {
        if (
            !\str_ends_with($reference, self::EXTENSION)
            || \str_contains($reference, "\n")
            || \str_contains($reference, "\0")
        ) {
            return false;
        }

        // absolute paths: "/var/log/x.log", "\\server\share\x.log", "C:\x.log", "C:x.log"
        if (\preg_match('#^([/\\\\]|[a-zA-Z]:)#', $reference) === 1) {
            return false;
        }

        // ".." segments: "../x.log", "ab/../../x.log"
        return !\in_array('..', \explode('/', \str_replace('\\', '/', $reference)), true);
    }

    private function buildLogger(string $reference): StreamJobExecutionLogger
    {
        return new StreamJobExecutionLogger(
            absolutePath: $this->directory . \DIRECTORY_SEPARATOR . $reference,
            reference: $reference,
            clock: $this->clock,
            processors: $this->processors,
            formatter: $this->formatter,
        );
    }

    /**
     * Splits a hash of the job execution id into subdirectory segments, based on configured depth and segment length.
     * Hashing spreads files evenly, even when ids start with a timestamp (uniqid, ULID, time based UUID).
     * For example, with subDirectories=2 and charsPerDirectory=2, the id
     *   60996f72-4f54-4184-9268-35ffdecf0de6
     * which hash starts with "4469", is stored at:
     *   └─ 44/
     *     └─ 69/
     *       └─ 60996f72-4f54-4184-9268-35ffdecf0de6.log
     */
    private function subdir(string $id): string
    {
        if ($this->subDirectories === 0) {
            return '';
        }

        $hash = \hash(self::HASH_ALGORITHM, $id);

        $parts = [];
        for ($level = 0; $level < $this->subDirectories; $level++) {
            $parts[] = \substr($hash, $level * $this->charsPerDirectory, $this->charsPerDirectory);
        }

        return \implode('/', $parts);
    }
}
