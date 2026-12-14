<?php

declare(strict_types=1);

namespace Yokai\Batch\Logger\File;

use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Yokai\Batch\Clock\DefaultTimezone;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Logger\JobExecutionLoggerInterface;

/**
 * A {@see JobExecutionLoggerInterface} implementation that writes logs to a file of a {@see LogDirectory}.
 * The reference stored with the job execution is the path of the file, relative to the directory.
 *
 * The file is opened, in append mode, when the first line is written, and closed when the logger is destroyed.
 * Its directory is created if needed: the logger may have been restored on another server than the one which created it.
 * Every line is written at once, and goes to the disk immediately: logs are kept, even if the process is killed.
 *
 * Writing a line never throws, a job must not fail because of its logs:
 * the first line that cannot be written triggers a warning, next ones that cannot be written are lost silently.
 * If an error handler turns the warning into an exception, the message is sent to {@see error_log()} instead.
 */
final class FileJobExecutionLogger extends AbstractLogger implements JobExecutionLoggerInterface
{
    private readonly LogLineFormatter $formatter;

    private readonly string $path;

    /**
     * @var resource|null
     */
    private $handle = null;

    private bool $warned = false;

    /**
     * @throws InvalidArgumentException If the reference does not designate a log file of the directory.
     */
    public function __construct(
        private readonly LogDirectory $directory,
        private readonly string $reference,
        private readonly ClockInterface $clock,
    ) {
        $this->formatter = new LogLineFormatter();
        $this->path = $directory->pathOf($reference);
    }

    /**
     * Closes the log file.
     */
    public function __destruct()
    {
        if ($this->handle !== null) {
            \fclose($this->handle);
        }
    }

    /**
     * A clone opens the log file on its own: the original closes its file when destroyed.
     */
    public function __clone()
    {
        $this->handle = null;
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $line = $this->formatter->format(DefaultTimezone::now($this->clock), $level, $message, $context) . \PHP_EOL;

        if ($this->handle === null) {
            $handle = @\fopen($this->path, 'a');
            if ($handle === false) {
                // The directory may not exist on this server, or may have been removed since the logger was created.
                @\mkdir(\dirname($this->path), 0777, true);
                $handle = @\fopen($this->path, 'a');
            }
            if ($handle === false) {
                $this->warn(\sprintf('Cannot open job execution log file "%s".', $this->path));

                return;
            }
            $this->handle = $handle;
        }

        if (@\fwrite($this->handle, $line) !== \strlen($line)) {
            $this->warn(\sprintf('Cannot write to job execution log file "%s".', $this->path));
        }
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getLogs(): iterable
    {
        return $this->directory->read($this->reference);
    }

    public function getLogsContent(): string
    {
        return $this->directory->content($this->reference);
    }

    /**
     * Triggers a warning, only once per logger.
     * An error handler may turn the warning into an exception: it is caught, writing a log must never throw,
     * and the message is sent to the error log of PHP instead, so it is not lost.
     */
    private function warn(string $message): void
    {
        if ($this->warned) {
            return;
        }
        $this->warned = true;

        try {
            \trigger_error($message, \E_USER_WARNING);
        } catch (\Throwable) {
            \error_log($message);
        }
    }
}
