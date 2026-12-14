<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;
use Yokai\Batch\Logger\File\LogDirectory;

/** @var ClockInterface $clock */

// Subdirectory names are taken from a hash of the job execution id.
// With subDirectories: 2, charsPerDirectory: 2, a job execution id
// "60996f72-4f54-4184-9268-35ffdecf0de6" would be stored at:
// /var/log/batch/44/69/60996f72-4f54-4184-9268-35ffdecf0de6.log

new StreamJobExecutionLoggerFactory(
    directory: new LogDirectory('/var/log/batch', subDirectories: 2, charsPerDirectory: 2),
    clock: $clock,
);
