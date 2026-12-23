<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Integration;

use Yokai\Batch\BatchStatus;
use Yokai\Batch\Finder\CallbackFinder;
use Yokai\Batch\Job\Item\Exception\SkipItemException;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\CallbackProcessor;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Reader\IndexWithReader;
use Yokai\Batch\Job\Item\Reader\StaticIterableReader;
use Yokai\Batch\Job\Item\Writer\NullWriter;
use Yokai\Batch\Job\Item\Writer\RoutingWriter;
use Yokai\Batch\Job\Item\Writer\TransformingWriter;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Test\Job\Item\Writer\InMemoryWriter;

/**
 * An item job with a batch size of 100, that routes orders to a writer transforming them:
 * the skipped order is reported with the index the reader gave to it, not with its position in the batch.
 */
final class ItemJobSkipInWriterTest extends JobTestCase
{
    private InMemoryWriter $orders;

    protected function getJobName(): string
    {
        return 'item-job-skip-in-writer';
    }

    protected function createJob(JobExecutionStorageInterface $executionStorage): JobInterface
    {
        $orders = [];
        foreach (\range(1, 300) as $number) {
            $orders[] = ['reference' => 'ORD-' . $number, 'amount' => $number % 2 === 0 ? $number : 0];
        }

        $this->orders = new InMemoryWriter();
        $paidOrders = new TransformingWriter(
            new CallbackProcessor(function (array $order): array {
                if ($order['reference'] === 'ORD-250') {
                    throw SkipItemException::withWarning($order, 'Order is disputed');
                }

                return $order + ['paid' => true];
            }),
            $this->orders,
        );

        return new ItemJob(
            100,
            IndexWithReader::withArrayKey(new StaticIterableReader($orders), 'reference'),
            new NullProcessor(),
            new RoutingWriter(new CallbackFinder(
                [[fn(array $order) => $order['amount'] > 0, $paidOrders]],
                new NullWriter(),
            )),
            self::ticker($executionStorage),
        );
    }

    protected function assertAgainstExecution(
        JobExecutionStorageInterface $jobExecutionStorage,
        JobExecution $jobExecution,
    ): void {
        parent::assertAgainstExecution($jobExecutionStorage, $jobExecution);

        self::assertSame(BatchStatus::Completed, $jobExecution->getStatus());
        $warnings = $jobExecution->getWarnings();
        self::assertCount(1, $warnings);
        self::assertSame('Order is disputed', $warnings[0]->getMessage());
        self::assertSame('ORD-250', $warnings[0]->getContext()['itemIndex']);
        self::assertStringContainsString(
            'Skipping item in writer transformation ORD-250.',
            $jobExecution->getLogger()->getLogsContent(),
        );

        self::assertCount(149, $this->orders->getItems());
        [, , $lastBatchIndexes] = $this->orders->getBatchIndexes();
        self::assertNotContains('ORD-250', $lastBatchIndexes);
        self::assertSame('ORD-202', $lastBatchIndexes[0]);
        self::assertSame('ORD-300', $lastBatchIndexes[48]);
    }
}
