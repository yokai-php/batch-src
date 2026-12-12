<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Yokai\Batch\Job\Item\ItemWriterInterface;
use Yokai\Batch\Job\Item\Writer\DispatchEventsWriter;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/** @var EventDispatcherInterface $eventDispatcher any implementation of PSR-14 */
/** @var JobRegistry $jobRegistry */
/** @var JobExecutionStorageInterface $jobExecutionStorage */
/** @var ItemWriterInterface $writer the writer of your item job */
/** @var ClockInterface $clock */

// PreExecuteEvent, ExceptionEvent and PostExecuteEvent are dispatched by the job executor.
$jobExecutor = new JobExecutor($jobRegistry, $jobExecutionStorage, $eventDispatcher, $clock);

// PreWriteEvent and PostWriteEvent are dispatched by this writer, around the one it decorates.
$writer = new DispatchEventsWriter($eventDispatcher, $writer);
