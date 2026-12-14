<?php

declare(strict_types=1);

namespace Yokai\Batch\Logger;

use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Yokai\Batch\Clock\DefaultTimezone;
use Yokai\Batch\Logger\File\FileJobExecutionLogger;
use Yokai\Batch\Logger\File\LogLineFormatter;

/**
 * A {@see JobExecutionLoggerInterface} implementation that accumulates logs in an in-memory string.
 *
 * The logs are the reference: they are stored with the job execution.
 * Lines are formatted by {@see LogLineFormatter}, like the ones of {@see FileJobExecutionLogger}.
 * Use {@see NullJobExecutionLogger} to discard all logs.
 */
final class InMemoryJobExecutionLogger extends AbstractLogger implements JobExecutionLoggerInterface
{
    private readonly LogLineFormatter $formatter;

    public function __construct(
        private readonly ClockInterface $clock,
        private string $logs = '',
    ) {
        $this->formatter = new LogLineFormatter();
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->logs .= $this->formatter->format(DefaultTimezone::now($this->clock), $level, $message, $context)
            . \PHP_EOL;
    }

    public function getReference(): string
    {
        return $this->logs;
    }

    public function getLogs(): iterable
    {
        $content = $this->logs;
        if ($content === '') {
            return;
        }

        yield from \explode(\PHP_EOL, \rtrim($content, \PHP_EOL));
    }

    public function getLogsContent(): string
    {
        return $this->logs;
    }
}
