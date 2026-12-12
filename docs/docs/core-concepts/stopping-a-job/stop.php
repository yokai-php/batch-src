<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\CannotStopJobExecutionException;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

/** @var StoppableJobExecutionStorageInterface $storage */
/** @var ClockInterface $clock */

$stopper = new JobExecutionStopper($storage, $clock);
$execution = $storage->retrieve('import', '6e2b4c5d8a1f3');

try {
    $stopper->stop($execution);
} catch (CannotStopJobExecutionException $exception) {
    // the job execution has already ended: there is nothing to stop
    throw $exception;
}

if ($execution->getStatus() === BatchStatus::Stopped) {
    // it had not started yet: it is stopped, and will not be executed
} else {
    // it is running: it stops at its next safe point
}
