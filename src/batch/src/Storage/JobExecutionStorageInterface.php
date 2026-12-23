<?php

declare(strict_types=1);

namespace Yokai\Batch\Storage;

use Yokai\Batch\Exception\CannotRemoveJobExecutionException;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Launcher\JobLauncherInterface;

/**
 * Whenever a job is executed, a {@see JobExecution} will be created.
 * The storage is responsible for adding a persistence layer for these job's execution.
 */
interface JobExecutionStorageInterface
{
    /**
     * Persist the execution on the storage.
     *
     * This method is used natively by the {@see JobLauncherInterface},
     * before and after a job's execution.
     *
     * A job execution that has ended in the storage should never be stored back as pending or running:
     * the storages of the library throw a {@see JobExecutionAlreadyFinishedException} instead,
     * deciding from the status stored in the same operation as the write.
     *
     * @throws CannotStoreJobExecutionException
     * @throws JobExecutionAlreadyFinishedException If the execution given is pending or running,
     *                                              while the one stored has ended.
     */
    public function store(JobExecution $execution): void;

    /**
     * Remove the execution from the storage.
     * The logs of the execution are deleted too, before the execution itself
     * (see {@see \Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface::delete()}):
     * when they cannot be deleted, the execution is not removed.
     * Do not remove an execution that is still running: the logs it writes afterward would be lost.
     *
     * This method is not used natively.
     *
     * @throws CannotRemoveJobExecutionException
     */
    public function remove(JobExecution $execution): void;

    /**
     * Retrieve an execution from the storage.
     *
     * This method is used natively by the {@see JobLauncherInterface},
     * before a job's execution when id is provided from the outside.
     *
     * @throws JobExecutionNotFoundException
     */
    public function retrieve(string $jobName, string $executionId): JobExecution;
}
