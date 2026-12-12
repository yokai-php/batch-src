<?php

declare(strict_types=1);

namespace Yokai\Batch\Logger\File;

use Yokai\Batch\Exception\CannotDeleteLogsException;
use Yokai\Batch\Exception\FilesystemException;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\FileJobExecutionLoggerFactory;

/**
 * The directory where job execution logs are written, one file per job execution.
 * Shared by the loggers writing log files, {@see FileJobExecutionLoggerFactory} for instance:
 * they name, find, read and delete log files the same way, so they read the files of each other.
 *
 * The reference of the logs is the path of the file, relative to the directory, with "/" as separator.
 * A reference is read from the storage of job executions, so it is not trusted:
 * a reference that could designate a file outside the directory is refused.
 */
final readonly class LogDirectory
{
    /**
     * Subdirectory names are taken from this hash of the job execution id.
     */
    private const HASH_ALGORITHM = 'xxh128';
    private const HASH_LENGTH = 32;

    private const EXTENSION = '.log';

    /**
     * The longest file name most filesystems accept, in bytes.
     */
    private const MAX_FILE_NAME_LENGTH = 255;

    /**
     * @param string $directory         Directory where log files are stored.
     * @param int    $subDirectories    Number of subdirectory levels (0 stores all files flat in the directory).
     * @param int    $charsPerDirectory Number of characters in each subdirectory name.
     */
    public function __construct(
        private string $directory,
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

    /**
     * The reference of the log file of a job execution.
     * The id is encoded to name the file: it may come from outside (the "_id" parameter),
     * and must not designate a file outside the directory. Usual ids (uniqid, UUID, ULID) are left unchanged.
     *
     * @throws InvalidArgumentException If the id is too long to name a file.
     */
    public function referenceFor(string $jobExecutionId): string
    {
        $fileName = \rawurlencode($jobExecutionId) . self::EXTENSION;
        if (\strlen($fileName) > self::MAX_FILE_NAME_LENGTH) {
            throw new InvalidArgumentException(
                \sprintf('Job execution id "%s" is too long to name a log file.', $jobExecutionId),
            );
        }

        $subdir = $this->subdir($jobExecutionId);

        return ($subdir !== '' ? $subdir . '/' : '') . $fileName;
    }

    /**
     * Whether a logs reference designates a log file of this directory.
     * References are always relative paths to a ".log" file.
     * Anything else was created by another logger factory: in-memory logs for instance.
     */
    public function isReference(string $logsReference): bool
    {
        if (
            !\str_ends_with($logsReference, self::EXTENSION)
            || \str_contains($logsReference, "\n")
            || \str_contains($logsReference, "\0")
        ) {
            return false;
        }

        // absolute paths: "/var/log/x.log", "\\server\share\x.log", "C:\x.log", "C:x.log"
        if (\preg_match('#^([/\\\\]|[a-zA-Z]:)#', $logsReference) === 1) {
            return false;
        }

        // ".." segments: "../x.log", "ab/../../x.log"
        return !\in_array('..', \explode('/', \str_replace('\\', '/', $logsReference)), true);
    }

    /**
     * The path of the log file designated by a reference.
     *
     * @throws InvalidArgumentException If the reference does not designate a log file of this directory.
     */
    public function pathOf(string $logsReference): string
    {
        if (!$this->isReference($logsReference)) {
            throw new InvalidArgumentException(
                \sprintf('"%s" is not a reference to a log file.', $logsReference),
            );
        }

        return $this->directory . \DIRECTORY_SEPARATOR . $logsReference;
    }

    /**
     * Reads the log file line by line, without loading it in memory.
     * A log file that does not exist (yet, or anymore) has no lines.
     *
     * @return iterable<string>
     */
    public function read(string $logsReference): iterable
    {
        $handle = @\fopen($this->pathOf($logsReference), 'r');
        if ($handle === false) {
            return;
        }

        try {
            while (($line = \fgets($handle)) !== false) {
                yield \rtrim($line, "\n\r");
            }
        } finally {
            \fclose($handle);
        }
    }

    /**
     * Reads the whole log file.
     * A log file that does not exist (yet, or anymore) is empty.
     */
    public function content(string $logsReference): string
    {
        $content = @\file_get_contents($this->pathOf($logsReference));
        if ($content === false) {
            return '';
        }

        return $content;
    }

    /**
     * Deletes the log file. A log file that does not exist (anymore) is not an error.
     * Subdirectories are kept, even when empty: removing them would race with the creation of another log file.
     *
     * @throws CannotDeleteLogsException If the log file exists but cannot be deleted.
     */
    public function delete(string $logsReference): void
    {
        $path = $this->pathOf($logsReference);
        if (@\unlink($path) || !\file_exists($path)) {
            return;
        }

        throw new CannotDeleteLogsException($logsReference, FilesystemException::cannotRemoveFile($path));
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
