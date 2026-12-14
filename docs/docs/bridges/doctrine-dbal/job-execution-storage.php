<?php

declare(strict_types=1);

use Doctrine\Persistence\ConnectionRegistry;
use Psr\Clock\ClockInterface;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;

/** @var ConnectionRegistry $connectionRegistry */
/** @var ClockInterface $clock */

new DoctrineDBALJobExecutionStorage($connectionRegistry, new InMemoryJobExecutionLoggerFactory($clock), [
    // 'connection' => 'default', // omit to use the default connection, or pick any registered connection name
    'table' => 'yokai_batch_job_execution', // change table name if you need
]);
