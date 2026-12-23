<?php

declare(strict_types=1);

use League\Flysystem\FilesystemOperator;
use Psr\Clock\ClockInterface;
use Yokai\Batch\Bridge\League\Flysystem\Job\CopyFilesJob;
use Yokai\Batch\Bridge\League\Flysystem\Job\DeleteFilesJob;
use Yokai\Batch\Bridge\League\Flysystem\Job\MoveFilesJob;
use Yokai\Batch\Bridge\League\Flysystem\Job\Parameters\ListFilesParameterAccessor;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Reader\ParameterAccessorReader;
use Yokai\Batch\Job\Item\Writer\LaunchJobForEachItemWriter;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\Job\Parameters\ReplaceWithVariablesParameterAccessor;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Launcher\JobLauncherInterface;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/** @var FilesystemOperator $remote filesystem where files are dropped (S3, SFTP, ...) */
/** @var FilesystemOperator $local local filesystem, with "/var/batch" as root directory */
/** @var JobLauncherInterface $launcher */
/** @var JobExecutionStorageInterface $jobExecutionStorage */
/** @var JobExecutionTicker $ticker */
/** @var ClockInterface $clock */

$executionDir = new ReplaceWithVariablesParameterAccessor(new StaticValueParameterAccessor('processing/{id}'), $clock);

JobWithChildJobs::withAnonymousChildren(
    [
        // move CSV files from "inbox/" to "processing/{id}/" on the remote filesystem
        'claim' => new MoveFilesJob(
            location: new ListFilesParameterAccessor(
                filesystem: $remote,
                location: new StaticValueParameterAccessor('inbox'),
                filter: ListFilesParameterAccessor::withExtension('csv'),
            ),
            source: $remote,
            destination: $remote,
            transformLocation: fn(string $path, JobExecution $execution) => \sprintf(
                'processing/%s/%s',
                $execution->getId(),
                \basename($path),
            ),
        ),
        // copy files from "processing/{id}/" on the remote filesystem, to the same path on the local filesystem
        'download' => new CopyFilesJob(
            location: new ListFilesParameterAccessor($remote, $executionDir),
            source: $remote,
            destination: $local,
        ),
        // launch the "import-orders-file" job for each local file, it can use any file reader
        'import' => new ItemJob(
            1,
            new ParameterAccessorReader(new ListFilesParameterAccessor($local, $executionDir)),
            new NullProcessor(),
            new LaunchJobForEachItemWriter(
                $launcher,
                'import-orders-file',
                fn(string $path) => ['file' => '/var/batch/' . $path],
            ),
            $ticker,
        ),
        // move files from "processing/{id}/" to "archive/{id}/" on the remote filesystem
        'archive' => new MoveFilesJob(
            location: new ListFilesParameterAccessor($remote, $executionDir),
            source: $remote,
            destination: $remote,
            transformLocation: fn(string $path) => 'archive/' . \substr($path, \strlen('processing/')),
        ),
        // delete files from "processing/{id}/" on the local filesystem
        'cleanup' => new DeleteFilesJob(
            location: new ListFilesParameterAccessor($local, $executionDir),
            filesystem: $local,
        ),
    ],
    $jobExecutionStorage,
    $clock,
    ticker: $ticker,
);
