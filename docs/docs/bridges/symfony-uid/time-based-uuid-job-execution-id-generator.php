<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Factory\UuidFactory;
use Yokai\Batch\Bridge\Symfony\Uid\Factory\TimeBasedUuidJobExecutionIdGenerator;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;

/** @var ClockInterface $clock */

(new JobExecutionFactory(
    new TimeBasedUuidJobExecutionIdGenerator(new UuidFactory()),
    new NullJobExecutionParametersBuilder(),
    new InMemoryJobExecutionLoggerFactory($clock),
    $clock,
))->create('job.foo');
