<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;

/** @var ClockInterface $clock */

new StreamJobExecutionLoggerFactory(
    directory: '/var/log/batch',
    clock: $clock,
);
