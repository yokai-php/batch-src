<?php

declare(strict_types=1);

use League\Flysystem\FilesystemOperator;
use Psr\Clock\ClockInterface;
use Yokai\Batch\Bridge\League\Flysystem\Job\MoveFilesJob;
use Yokai\Batch\Bridge\OpenSpout\Writer\FlatFileWriter;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\ItemProcessorInterface;
use Yokai\Batch\Job\Item\ItemReaderInterface;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\Job\Parameters\ReplaceWithVariablesParameterAccessor;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/** @var FilesystemOperator $remote filesystem where files are expected (S3, SFTP, ...) */
/** @var FilesystemOperator $local local filesystem, with "/var/batch" as root directory */
/** @var ItemReaderInterface $productReader */
/** @var ItemProcessorInterface $productProcessor */
/** @var JobExecutionStorageInterface $jobExecutionStorage */
/** @var JobExecutionTicker $ticker */
/** @var ClockInterface $clock */

JobWithChildJobs::withAnonymousChildren(
    [
        // write products to "{id}/products.csv" on the local filesystem, it can use any file writer
        'export' => new ItemJob(
            500,
            $productReader,
            $productProcessor,
            new FlatFileWriter(
                filePath: new ReplaceWithVariablesParameterAccessor(
                    new StaticValueParameterAccessor('/var/batch/{id}/products.csv'),
                    $clock,
                ),
                headers: ['sku', 'price'],
            ),
            $ticker,
        ),
        // move the file from the local filesystem, to "outbox/products-{id}.csv" on the remote filesystem
        'upload' => new MoveFilesJob(
            location: new ReplaceWithVariablesParameterAccessor(
                new StaticValueParameterAccessor('{id}/products.csv'),
                $clock,
            ),
            source: $local,
            destination: $remote,
            transformLocation: fn(string $path, JobExecution $execution) => \sprintf(
                'outbox/products-%s.csv',
                $execution->getId(),
            ),
        ),
    ],
    $jobExecutionStorage,
    $clock,
    ticker: $ticker,
);
