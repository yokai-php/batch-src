<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Integration;

use OpenSpout\Reader\XLSX\Reader;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Bridge\OpenSpout\Writer\FlatFileWriter;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\CallbackProcessor;
use Yokai\Batch\Job\Item\Reader\StaticIterableReader;
use Yokai\Batch\Job\Item\Writer\ChainWriter;
use Yokai\Batch\Job\Item\Writer\Filesystem\JsonLinesWriter;
use Yokai\Batch\Job\Item\Writer\Filesystem\PartialOutput;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

/**
 * An item job that fails on the 250th item, with a batch size of 100:
 * the 200 first items are written, and every file writer releases its file.
 */
final class ItemJobFailingMidwayTest extends JobTestCase
{
    private const OUTPUT = self::OUTPUT_DIR . '/item-job-failing-midway';

    protected function getJobName(): string
    {
        return 'item-job-failing-midway';
    }

    protected function createJob(JobExecutionStorageInterface $executionStorage): JobInterface
    {
        return new ItemJob(
            100,
            new StaticIterableReader(\range(1, 300)),
            new CallbackProcessor(function (int $item): array {
                if ($item === 250) {
                    throw new \RuntimeException('Cannot process item 250');
                }

                return ['item' => $item];
            }),
            new ChainWriter([
                // kept by default: closed, readable, and truncated
                new FlatFileWriter(new StaticValueParameterAccessor(self::OUTPUT . '/kept.xlsx')),
                new JsonLinesWriter(new StaticValueParameterAccessor(self::OUTPUT . '/kept.jsonl')),
                // deleted
                new JsonLinesWriter(
                    new StaticValueParameterAccessor(self::OUTPUT . '/deleted.jsonl'),
                    PartialOutput::Delete,
                ),
                // never renamed to its path
                new FlatFileWriter(
                    filePath: new StaticValueParameterAccessor(self::OUTPUT . '/temporary.csv'),
                    temporarySuffix: '.partial',
                ),
            ]),
            self::ticker($executionStorage),
        );
    }

    protected function assertAgainstExecution(
        JobExecutionStorageInterface $jobExecutionStorage,
        JobExecution $jobExecution,
    ): void {
        parent::assertAgainstExecution($jobExecutionStorage, $jobExecution);

        self::assertSame(BatchStatus::Failed, $jobExecution->getStatus());
        self::assertSame('Cannot process item 250', $jobExecution->getFailures()[0]->getMessage());
        self::assertSame(200, $jobExecution->getSummary()->get('write'));

        $reader = new Reader();
        $reader->open(self::OUTPUT . '/kept.xlsx');
        $rows = 0;
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows++;
            }
        }
        $reader->close();
        self::assertSame(200, $rows);

        self::assertCount(200, \file(self::OUTPUT . '/kept.jsonl'));
        self::assertFileDoesNotExist(self::OUTPUT . '/deleted.jsonl');
        self::assertFileDoesNotExist(self::OUTPUT . '/temporary.csv');
        self::assertCount(200, \file(self::OUTPUT . '/temporary.csv.partial'));
    }
}
