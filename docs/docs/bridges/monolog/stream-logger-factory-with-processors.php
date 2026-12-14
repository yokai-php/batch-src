<?php

declare(strict_types=1);

use Monolog\Formatter\JsonFormatter;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Clock\ClockInterface;
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;
use Yokai\Batch\Logger\File\LogDirectory;

/** @var ClockInterface $clock */

new StreamJobExecutionLoggerFactory(
    directory: new LogDirectory('/var/log/batch'),
    clock: $clock,
    processors: [new PsrLogMessageProcessor()],
    formatter: new JsonFormatter(),
);
