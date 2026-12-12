<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Monolog;

use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\ProcessorInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Logger\File\LogDirectory;
use Yokai\Batch\Logger\JobExecutionLoggerInterface;

/**
 * A {@see JobExecutionLoggerInterface} implementation that writes logs to a stream via Monolog.
 *
 * Builds its own Monolog stack internally from the log file and optional processors/formatter.
 * The reference stored alongside the job execution is a path relative to the {@see LogDirectory},
 * keeping it portable across different environments. Logs are read back by the {@see LogDirectory}.
 */
final class StreamJobExecutionLogger extends AbstractLogger implements JobExecutionLoggerInterface
{
    private readonly Logger $logger;

    /**
     * @param LogDirectory             $directory  Directory of the log file.
     * @param string                   $reference  Path of the log file relative to the directory, stored as the log reference.
     * @param ClockInterface           $clock      Clock giving the date of every log record.
     * @param list<ProcessorInterface> $processors Monolog processors applied to every log record.
     * @param FormatterInterface|null  $formatter  Optional Monolog formatter for the stream handler.
     *
     * @throws InvalidArgumentException If the reference does not designate a log file of the directory.
     */
    public function __construct(
        private readonly LogDirectory $directory,
        private readonly string $reference,
        ClockInterface $clock,
        array $processors = [],
        FormatterInterface|null $formatter = null,
    ) {
        $handler = new StreamHandler($directory->pathOf($reference));
        if ($formatter !== null) {
            $handler->setFormatter($formatter);
        }
        $this->logger = new Logger('yokai/batch', [$handler], $processors, clock: $clock);
    }

    /**
     * @param Level|LogLevel::* $level
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->logger->log($level, $message, $context);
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
}
