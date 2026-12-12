<?php

declare(strict_types=1);

namespace Yokai\Batch\Logger\File;

use Psr\Log\LogLevel;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;

/**
 * Formats a log record as a single line: "[Y-m-d H:i:s] LEVEL: message {context as JSON}".
 * Shared by {@see FileJobExecutionLogger} and {@see InMemoryJobExecutionLogger}, so both write the same lines.
 *
 * A line is always one line, and formatting never fails:
 * - new lines of the message are replaced by a space;
 * - invalid UTF-8 sequences of the context are replaced, values that cannot be encoded are replaced by null.
 */
final readonly class LogLineFormatter
{
    private const LEVELS = [
        LogLevel::DEBUG => 'DEBUG',
        LogLevel::INFO => 'INFO',
        LogLevel::NOTICE => 'NOTICE',
        LogLevel::WARNING => 'WARNING',
        LogLevel::ERROR => 'ERROR',
        LogLevel::CRITICAL => 'CRITICAL',
        LogLevel::ALERT => 'ALERT',
        LogLevel::EMERGENCY => 'EMERGENCY',
    ];

    /**
     * Formats a log record, without the end of line.
     *
     * @param mixed                $level   A PSR-3 log level, an unknown level is written as an empty string.
     * @param array<mixed, mixed>  $context
     */
    public function format(
        \DateTimeInterface $at,
        mixed $level,
        string|\Stringable $message,
        array $context,
    ): string {
        return \sprintf(
            '[%s] %s: %s %s',
            $at->format('Y-m-d H:i:s'),
            \is_string($level) ? self::LEVELS[$level] ?? '' : '',
            \str_replace(["\r\n", "\r", "\n"], ' ', (string)$message),
            \json_encode($context, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR),
        );
    }
}
