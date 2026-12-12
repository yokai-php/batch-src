<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job\Item;

use ArrayIterator;
use Closure;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Exception\JobExecutionStoppedException;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Item\Exception\SkipItemException;
use Yokai\Batch\Job\Item\ExpandProcessedItem;
use Yokai\Batch\Job\Item\ItemBatch;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\ItemProcessorInterface;
use Yokai\Batch\Job\Item\ItemReaderInterface;
use Yokai\Batch\Job\Item\ItemWriterInterface;
use Yokai\Batch\Job\Item\Processor\CallbackProcessor;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Reader\CallbackReader;
use Yokai\Batch\Job\Item\Reader\StaticIterableReader;
use Yokai\Batch\Job\Item\Writer\CallbackWriter;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Storage\NullJobExecutionStorage;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Job\Item\Processor\TestDebugProcessor;
use Yokai\Batch\Test\Job\Item\Reader\TestDebugReader;
use Yokai\Batch\Test\Job\Item\Writer\InMemoryWriter;
use Yokai\Batch\Test\Job\Item\Writer\TestDebugWriter;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;
use Yokai\Batch\Tests\Dummy\FailingComponent;
use Yokai\Batch\Tests\Dummy\SpyJobExecutionStorage;

final class ItemJobTest extends TestCase
{
    public function testExecute(): void
    {
        $reader = new TestDebugReader(
            new StaticIterableReader([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]),
        );
        $processor = new TestDebugProcessor(
            new CallbackProcessor(function (int|null $item) {
                if ($item > 9) {
                    throw SkipItemException::withWarning(
                        $item,
                        'Item is greater than 9 got ' . $item,
                        ['context' => 'phpunit'],
                    );
                }

                return $item * 10;
            }),
        );

        $debugWriter = new TestDebugWriter($writer = new InMemoryWriter());

        $job = new ItemJob(
            4,
            $reader,
            $processor,
            $debugWriter,
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );
        $job->execute(
            $execution = JobExecution::createRoot(
                '123456789',
                'export',
                new InMemoryJobExecutionLogger(new SystemClock())
            ),
        );

        self::assertSame([10, 20, 30, 40, 50, 60, 70, 80, 90], $writer->getItems());
        self::assertSame([[10, 20, 30, 40], [50, 60, 70, 80], [90]], $writer->getBatchItems());

        self::assertSame(12, $execution->getSummary()->get('read'), '12 items were read');
        self::assertSame(9, $execution->getSummary()->get('processed'), '9 items were processed');
        self::assertSame(3, $execution->getSummary()->get('skipped'), '3 items were skipped');
        self::assertSame(9, $execution->getSummary()->get('write'), '9 items were write');

        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString('DEBUG: Skipping item 9. {"context":"phpunit","item":10}', $logs);
        self::assertStringContainsString('DEBUG: Skipping item 10. {"context":"phpunit","item":11}', $logs);
        self::assertStringContainsString('DEBUG: Skipping item 11. {"context":"phpunit","item":12}', $logs);

        $warnings = $execution->getWarnings();
        self::assertCount(3, $warnings);
        foreach ([[0, 9, 10], [1, 10, 11], [2, 11, 12]] as [$warningIdx, $itemIdx, $paramValue]) {
            self::assertSame('Item is greater than 9 got ' . $paramValue, $warnings[$warningIdx]->getMessage());
            self::assertSame(['itemIndex' => $itemIdx, 'item' => $paramValue], $warnings[$warningIdx]->getContext());
        }

        $reader->assertWasConfigured();
        $reader->assertWasUsed();

        $processor->assertWasConfigured();
        $processor->assertWasUsed();

        $debugWriter->assertWasConfigured();
        $debugWriter->assertWasUsed();

        $reader->assertWasTerminatedWith(BatchStatus::Completed);
        $processor->assertWasTerminatedWith(BatchStatus::Completed);
        $debugWriter->assertWasTerminatedWith(BatchStatus::Completed);
    }

    public function testBoundsTheWarningsOfSkippedItems(): void
    {
        $job = new ItemJob(
            100,
            new StaticIterableReader((function () {
                for ($index = 0; $index < 10000; $index++) {
                    yield $index => new \ArrayObject(['sku' => \sprintf('SKU-%05d', $index)]);
                }
            })()),
            new CallbackProcessor(
                fn(\ArrayObject $item) => throw SkipItemException::onError(
                    $item,
                    new RuntimeException('Invalid email')
                ),
            ),
            new InMemoryWriter(),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );
        $job->execute($execution = self::execution());

        // Every skipped item is counted
        self::assertSame(10000, $execution->getSummary()->get('read'));
        self::assertSame(10000, $execution->getSummary()->get('skipped'));
        self::assertSame(10000, $execution->getSummary()->get('errored'));
        self::assertSame(10000, $execution->getSummary()->get('warnings'));
        self::assertSame(10000, $execution->countWarnings());

        // The default warning policy keeps 1,000 reduced warnings, the first 10 with the whole trace
        $warnings = $execution->getWarnings();
        self::assertCount(1000, $warnings);
        foreach ($warnings as $rank => $warning) {
            self::assertSame($rank, $warning->getItemIndex());
            $context = $warning->getContext();
            self::assertSame(\ArrayObject::class, $context['item']);
            foreach ($context as $value) {
                self::assertTrue($value === null || \is_scalar($value), 'The context of a warning keeps no object');
            }
            self::assertIsString($context['trace']);
            if ($rank < 10) {
                self::assertStringNotContainsString('…', $context['trace']);
            } else {
                self::assertLessThanOrEqual(11, \substr_count($context['trace'], "\n") + 1);
            }
        }
        self::assertStringEndsWith("\n…", $warnings[10]->getContext()['trace']);
    }

    public function testRepresentingAnItemNeverFailsTheJob(): void
    {
        $job = new ItemJob(
            10,
            new StaticIterableReader([new InvalidProduct(), new InvalidProduct()]),
            new CallbackProcessor(fn(InvalidProduct $item) => throw SkipItemException::withWarning(
                $item,
                'Name is blank'
            )),
            new InMemoryWriter(),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );
        $job->execute($execution = self::execution());

        self::assertSame(2, $execution->getSummary()->get('skipped'));
        self::assertSame(
            ['itemIndex' => 0, 'item' => InvalidProduct::class],
            $execution->getWarnings()[0]->getContext(),
        );
    }

    public function testExecuteWithoutItems(): void
    {
        $job = new ItemJob(
            4,
            $reader = new TestDebugReader(new StaticIterableReader([])),
            $processor = new TestDebugProcessor(new NullProcessor()),
            $writer = new TestDebugWriter($inner = new InMemoryWriter()),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        $job->execute(self::execution());

        self::assertSame([], $inner->getBatchItems());
        $reader->assertWasTerminatedWith(BatchStatus::Completed);
        $processor->assertWasNotUsed(true, true);
        $processor->assertWasTerminatedWith(BatchStatus::Completed);
        $writer->assertWasNotUsed(true, true);
        $writer->assertWasTerminatedWith(BatchStatus::Completed);
    }

    /**
     * @param Closure(TestDebugReader, TestDebugProcessor, TestDebugWriter): void $assertUsage
     */
    #[DataProvider('failingComponent')]
    public function testTerminateComponentsWhenExecutionFails(
        ItemReaderInterface $reader,
        ItemProcessorInterface $processor,
        ItemWriterInterface $writer,
        Closure $assertUsage,
    ): void {
        $job = new ItemJob(
            2,
            $debugReader = new TestDebugReader($reader),
            $debugProcessor = new TestDebugProcessor($processor),
            $debugWriter = new TestDebugWriter($writer),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        $error = null;

        try {
            $job->execute(self::execution());
        } catch (Throwable $error) {
        }

        self::assertInstanceOf(RuntimeException::class, $error);
        self::assertSame('Component failed', $error->getMessage());
        $assertUsage($debugReader, $debugProcessor, $debugWriter);
        $debugReader->assertWasTerminatedWith(BatchStatus::Failed);
        $debugProcessor->assertWasTerminatedWith(BatchStatus::Failed);
        $debugWriter->assertWasTerminatedWith(BatchStatus::Failed);
    }

    public static function failingComponent(): \Generator
    {
        $fail = fn() => throw new RuntimeException('Component failed');
        $failOnThirdItem = function () {
            yield 1;
            yield 2;
            yield 3;

            throw new RuntimeException('Component failed');
        };

        yield 'Reader fails' => [
            new CallbackReader($failOnThirdItem),
            new NullProcessor(),
            new InMemoryWriter(),
            function (TestDebugReader $reader, TestDebugProcessor $processor, TestDebugWriter $writer) {
                $reader->assertWasUsed();
                $processor->assertWasUsed();
                $writer->assertWasUsed();
            },
        ];
        yield 'Processor fails' => [
            new StaticIterableReader([1, 2, 3]),
            new CallbackProcessor($fail),
            new InMemoryWriter(),
            function (TestDebugReader $reader, TestDebugProcessor $processor, TestDebugWriter $writer) {
                $reader->assertWasUsed();
                $processor->assertWasUsed();
                $writer->assertWasNotUsed(true, true);
            },
        ];
        yield 'Writer fails' => [
            new StaticIterableReader([1, 2, 3]),
            new NullProcessor(),
            new CallbackWriter($fail),
            function (TestDebugReader $reader, TestDebugProcessor $processor, TestDebugWriter $writer) {
                $reader->assertWasUsed();
                $processor->assertWasUsed();
                $writer->assertWasUsed();
            },
        ];
    }

    public function testTerminateOnlyInitializedComponentsWhenInitializationFails(): void
    {
        $job = new ItemJob(
            2,
            $reader = new TestDebugReader(new StaticIterableReader([1, 2, 3])),
            $processor = new TestDebugProcessor(new FailingComponent(initialize: true)),
            $writer = new TestDebugWriter(new InMemoryWriter()),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        try {
            $job->execute(self::execution());
            self::fail('The job should have failed');
        } catch (RuntimeException $error) {
            self::assertSame('Cannot initialize', $error->getMessage());
        }

        $reader->assertWasNotUsed(true, true);
        $reader->assertWasTerminatedWith(BatchStatus::Failed);
        // initialized, but initialization failed: the processor released what it acquired itself
        $processor->assertWasNotUsed(true, false);
        $writer->assertWasNotConfigured();
        $writer->assertWasNotUsed(false, false);
    }

    public function testFailWhenTerminationFailsAfterSuccess(): void
    {
        $job = new ItemJob(
            2,
            $reader = new TestDebugReader(new StaticIterableReader([1, 2, 3])),
            $processor = new TestDebugProcessor(new FailingComponent(terminate: true)),
            $writer = new TestDebugWriter($inner = new InMemoryWriter()),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        try {
            $job->execute($execution = self::execution());
            self::fail('The job should have failed');
        } catch (RuntimeException $error) {
            self::assertSame('Cannot terminate with Completed', $error->getMessage());
        }

        self::assertSame([[1, 2], [3]], $inner->getBatchItems());
        $reader->assertWasTerminatedWith(BatchStatus::Completed);
        $processor->assertWasTerminatedWith(BatchStatus::Completed);
        // the job will fail: following components are told so
        $writer->assertWasTerminatedWith(BatchStatus::Failed);
        self::assertStringNotContainsString('An error occurred', $execution->getLogger()->getLogsContent());
    }

    public function testLogErrorsWhenTerminationFailsAfterAnotherError(): void
    {
        $job = new ItemJob(
            2,
            $reader = new TestDebugReader(new FailingComponent(terminate: true)),
            $processor = new TestDebugProcessor(new FailingComponent(terminate: true)),
            $writer = new TestDebugWriter(new CallbackWriter(fn() => throw new LogicException('Cannot write'))),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        try {
            $job->execute($execution = self::execution());
            self::fail('The job should have failed');
        } catch (LogicException $error) {
            self::assertSame('Cannot write', $error->getMessage());
        }

        $reader->assertWasTerminatedWith(BatchStatus::Failed);
        $processor->assertWasTerminatedWith(BatchStatus::Failed);
        $writer->assertWasTerminatedWith(BatchStatus::Failed);
        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString(
            'ERROR: An error occurred while terminating ' . TestDebugReader::class . '.',
            $logs,
        );
        self::assertStringContainsString(
            'ERROR: An error occurred while terminating ' . TestDebugProcessor::class . '.',
            $logs,
        );
        self::assertStringContainsString('Cannot terminate with Failed', $logs);
    }

    public function testTerminateFailingAfterSuccessDoesNotHideFollowingErrors(): void
    {
        $job = new ItemJob(
            2,
            new FailingComponent(terminate: true),
            $processor = new TestDebugProcessor(new FailingComponent(terminate: true)),
            new InMemoryWriter(),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        try {
            $job->execute($execution = self::execution());
            self::fail('The job should have failed');
        } catch (RuntimeException $error) {
            self::assertSame('Cannot terminate with Completed', $error->getMessage());
        }

        $processor->assertWasTerminatedWith(BatchStatus::Failed);
        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString(
            'ERROR: An error occurred while terminating ' . TestDebugProcessor::class . '.',
            $logs,
        );
        self::assertStringContainsString('Cannot terminate with Failed', $logs);
    }

    #[DataProvider('expand')]
    public function testWithExpandItem(Closure $callback): void
    {
        $job = new ItemJob(
            4,
            new StaticIterableReader(['eggplant', 'tomato', 'avocado']),
            new CallbackProcessor($callback),
            $writer = new InMemoryWriter(),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        $job->execute(
            $execution = JobExecution::createRoot('123456', 'testing', new InMemoryJobExecutionLogger(
                new SystemClock()
            ))
        );

        self::assertSame(
            [
                'fruit:eggplant',
                'vegetable:eggplant',
                'fruit:tomato',
                'vegetable:tomato',
                'fruit:avocado',
                'vegetable:avocado',
            ],
            $writer->getItems(),
        );
        self::assertSame(3, $execution->getSummary()->get('read'));
        self::assertSame(3, $execution->getSummary()->get('processed'));
        self::assertSame(6, $execution->getSummary()->get('write'));
    }

    public function testWriteItemsWithTheirReadIndex(): void
    {
        $reader = function () {
            yield 10 => 'ten';
            yield 'eleven' => 'skipped';
            yield 'twelve' => 'twelve';
            yield '13' => 'thirteen';
            yield 10 => 'ten again';
            yield 14 => 'expanded';
            yield 15 => 'fifteen';
        };
        $job = new ItemJob(
            3,
            new CallbackReader($reader),
            new CallbackProcessor(fn(string $item) => match ($item) {
                'skipped' => throw SkipItemException::justSkip($item),
                'expanded' => new ExpandProcessedItem(['expanded 1', 'expanded 2', 'expanded 3']),
                default => $item,
            }),
            $writer = new TestDebugWriter($inner = new InMemoryWriter()),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        $job->execute($execution = self::execution());

        // every item is written, with the index it had in the reader, even repeated, even expanded
        self::assertSame(
            [
                ['ten', 'twelve', 'thirteen'],
                ['ten again', 'expanded 1', 'expanded 2'],
                ['expanded 3', 'fifteen'],
            ],
            $inner->getBatchItems(),
        );
        self::assertSame([[10, 'twelve', '13'], [10, 14, 14], [14, 15]], $inner->getBatchIndexes());
        self::assertSame(8, $execution->getSummary()->get('write'));
    }

    public function testItemJobWritesAnItemBatch(): void
    {
        $batches = [];
        $job = new ItemJob(
            2,
            new StaticIterableReader([1, 2, 3]),
            new NullProcessor(),
            new CallbackWriter(function (iterable $items) use (&$batches) {
                $batches[] = $items;
            }),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        $job->execute(self::execution());

        self::assertCount(2, $batches);
        self::assertInstanceOf(ItemBatch::class, $batches[0]);
        self::assertInstanceOf(ItemBatch::class, $batches[1]);
        // a new batch each time: the writer may keep it
        self::assertSame([1, 2], \iterator_to_array($batches[0], false));
        self::assertSame([3], \iterator_to_array($batches[1], false));
    }

    public function testWriteCountIsTheNumberOfItemsGivenToTheWriter(): void
    {
        $job = new ItemJob(
            2,
            new StaticIterableReader([1, 2, 3]),
            new NullProcessor(),
            new CallbackWriter(function (ItemBatch $items) {
                $items->add(99, 'added by the writer');
            }),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        $job->execute($execution = self::execution());

        self::assertSame(3, $execution->getSummary()->get('write'));
    }

    public function testInvalidReadIndexType(): void
    {
        $reader = function () {
            yield null => 'item';
        };
        $job = new ItemJob(
            2,
            new CallbackReader($reader),
            new NullProcessor(),
            $writer = new TestDebugWriter(new InMemoryWriter()),
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );

        try {
            $job->execute(self::execution());
            self::fail('The job should have failed');
        } catch (UnexpectedValueException $error) {
            self::assertSame(
                'The item reader must yield int or string keys, the index of each item.'
                . ' Expecting argument to be string|int, but got null.',
                $error->getMessage(),
            );
        }

        $writer->assertWasNotUsed(true, true);
    }

    /**
     * @param list<int|null> $expected The number of items written, each time the execution was stored.
     */
    #[DataProvider('alwaysStoredAfterLastBatch')]
    public function testAlwaysStoresAfterTheLastBatch(array $items, array $expected): void
    {
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getSummary()->get('write'));
        $job = new ItemJob(
            2,
            new StaticIterableReader($items),
            new CallbackProcessor(fn(int $item) => $item > 0 ? $item : throw SkipItemException::justSkip($item)),
            new InMemoryWriter(),
            new JobExecutionTicker($storage, new SystemClock(), 0),
        );

        $job->execute(self::execution());

        self::assertSame($expected, $storage->getStored());
    }

    public static function alwaysStoredAfterLastBatch(): \Generator
    {
        yield 'Last batch is full' => [[1, 2, 3, 4], [2, 4, 4]];
        yield 'Last batch is partial' => [[1, 2, 3, 4, 5], [2, 4, 5]];
        yield 'No item read' => [[], [null]];
        yield 'No item written' => [[0, 0, 0], [null]];
    }

    public function testStoresTheProgressAtMostOncePerInterval(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getSummary()->get('write'));
        $job = new ItemJob(
            2,
            new StaticIterableReader(\range(1, 10)),
            new NullProcessor(),
            // Each batch lasts 2 seconds
            new CallbackWriter(fn() => $clock->advance('PT2S')),
            new JobExecutionTicker($storage, $clock),
        );

        $execution = self::execution();
        $execution->setStartTime($clock->now());
        $job->execute($execution);

        // Batches end at 2, 4, 6, 8 and 10 seconds: stored at 6 seconds, then after the last batch
        self::assertSame([6, 10], $storage->getStored());
    }

    public function testStoresTheProgressBetweenTwoItemsRead(): void
    {
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getSummary()->get('write'));
        $job = new ItemJob(
            2,
            new StaticIterableReader(['a', 'b']),
            new CallbackProcessor(fn(string $item) => new ExpandProcessedItem([$item . 1, $item . 2, $item . 3])),
            new InMemoryWriter(),
            new JobExecutionTicker($storage, new SystemClock(), 0),
        );

        $job->execute(self::execution());

        // "a" fills a batch, "b" fills two: the progress is stored once for each, then after the last batch
        self::assertSame([2, 6, 6], $storage->getStored());
    }

    public function testUsesTheIntervalOfTheJobExecuted(): void
    {
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getSummary()->get('write'));
        $job = new ItemJob(
            2,
            new StaticIterableReader([1, 2, 3, 4]),
            new NullProcessor(),
            new InMemoryWriter(),
            new JobExecutionTicker($storage, new SystemClock(), 5, ['child' => 0]),
        );

        $root = self::execution();
        $root->addChildExecution($child = $root->createChildExecution('child'));
        $job->execute($child);

        // The interval of the child applies: the root execution is stored after each batch
        self::assertSame([null, null, null], $storage->getStored());
        self::assertSame(4, $child->getSummary()->get('write'));
    }

    public function testDoesNotStoreAfterAFailure(): void
    {
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getSummary()->get('write'));
        $job = new ItemJob(
            2,
            new CallbackReader(function () {
                yield 1;
                yield 2;
                yield 3;

                throw new RuntimeException('Cannot read the fourth item');
            }),
            new NullProcessor(),
            new InMemoryWriter(),
            new JobExecutionTicker($storage, new SystemClock(), 0),
        );

        try {
            $job->execute(self::execution());
            self::fail('The job should have failed');
        } catch (RuntimeException $error) {
            self::assertSame('Cannot read the fourth item', $error->getMessage());
        }

        self::assertSame([2], $storage->getStored());
    }

    public function testStopsAfterTheBatchDuringWhichAStopWasRequested(): void
    {
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getSummary()->get('write'));
        $job = new ItemJob(
            2,
            $reader = new TestDebugReader(new StaticIterableReader(\range(1, 10))),
            $processor = new TestDebugProcessor(new NullProcessor()),
            $writer = new TestDebugWriter(new CallbackWriter(function (iterable $items) use ($storage, &$written) {
                $written[] = $items = \iterator_to_array($items, false);
                if ($items === [3, 4]) {
                    // Another process requests a stop while the second batch is written
                    $storage->requestStop('testing', '123456', new DateTimeImmutable());
                }
            })),
            new JobExecutionTicker($storage, new SystemClock(), 0),
        );

        try {
            $job->execute($execution = self::execution());
            self::fail('The job should have stopped');
        } catch (JobExecutionStoppedException) {
        }

        // Stopped after the second batch, whose items are written, and counted
        self::assertSame([[1, 2], [3, 4]], $written);
        self::assertSame(4, $execution->getSummary()->get('read'));
        self::assertSame(4, $execution->getSummary()->get('write'));
        self::assertSame([2, 4], $storage->getStored());
        self::assertSame([], $execution->getFailures());
        $reader->assertWasTerminatedWith(BatchStatus::Stopped);
        $processor->assertWasTerminatedWith(BatchStatus::Stopped);
        $writer->assertWasTerminatedWith(BatchStatus::Stopped);
    }

    public function testNeverStopsInTheMiddleOfTheItemsExpandedFromAnItem(): void
    {
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getSummary()->get('write'));
        $job = new ItemJob(
            2,
            new StaticIterableReader(['a', 'b']),
            new CallbackProcessor(fn(string $item) => new ExpandProcessedItem([$item . 1, $item . 2, $item . 3])),
            $writer = new TestDebugWriter($inner = new InMemoryWriter()),
            new JobExecutionTicker($storage, new SystemClock(), 0),
        );
        // The stop is requested before the job starts: it learns it after the first batch
        $storage->requestStop('testing', '123456', new DateTimeImmutable());

        try {
            $job->execute($execution = self::execution());
            self::fail('The job should have stopped');
        } catch (JobExecutionStoppedException) {
        }

        // "a" fills a batch: the job stops after it, once the last item expanded from "a" is written
        self::assertSame([['a1', 'a2'], ['a3']], $inner->getBatchItems());
        self::assertSame(1, $execution->getSummary()->get('read'));
        self::assertSame(3, $execution->getSummary()->get('write'));
        $writer->assertWasTerminatedWith(BatchStatus::Stopped);
    }

    public function testCompletesWhenAStopIsRequestedDuringTheLastBatch(): void
    {
        $storage = new SpyJobExecutionStorage(fn(JobExecution $execution) => $execution->getSummary()->get('write'));
        $job = new ItemJob(
            2,
            $reader = new TestDebugReader(new StaticIterableReader([1, 2, 3, 4, 5])),
            $processor = new TestDebugProcessor(new NullProcessor()),
            $writer = new TestDebugWriter(new CallbackWriter(function (iterable $items) use ($storage) {
                if (\iterator_to_array($items, false) === [5]) {
                    $storage->requestStop('testing', '123456', new DateTimeImmutable());
                }
            })),
            new JobExecutionTicker($storage, new SystemClock(), 0),
        );

        $job->execute($execution = self::execution());

        // Every item was written: the job completes, its components are told so
        self::assertSame(5, $execution->getSummary()->get('write'));
        self::assertSame([2, 4, 5], $storage->getStored());
        $reader->assertWasTerminatedWith(BatchStatus::Completed);
        $processor->assertWasTerminatedWith(BatchStatus::Completed);
        $writer->assertWasTerminatedWith(BatchStatus::Completed);
    }

    /**
     * @param list<int> $items
     * @param list<int> $endedDuring The batch during which another process marks the job execution as failed.
     * @param list<list<int>> $expectedWritten
     */
    #[DataProvider('endedElsewhere')]
    public function testStopsWhenItsExecutionHasEndedElsewhere(
        array $items,
        array $endedDuring,
        array $expectedWritten,
    ): void {
        $failed = JobExecution::createRoot('123456', 'testing', new InMemoryJobExecutionLogger(new SystemClock()));
        $failed->setStatus(BatchStatus::Failed);
        $storage = new InMemoryJobExecutionStorage();
        $written = [];
        $job = new ItemJob(
            2,
            $reader = new TestDebugReader(new StaticIterableReader($items)),
            $processor = new TestDebugProcessor(new NullProcessor()),
            $writer = new TestDebugWriter(
                new CallbackWriter(function (iterable $batch) use ($storage, $failed, $endedDuring, &$written) {
                    $written[] = $batch = \iterator_to_array($batch, false);
                    if ($batch === $endedDuring) {
                        // Its process seemed dead: another process marks the job execution as failed
                        $storage->store($failed);
                    }
                }),
            ),
            new JobExecutionTicker($storage, new SystemClock(), 0),
        );
        $execution = self::execution();
        $execution->setStatus(BatchStatus::Running);

        try {
            $job->execute($execution);
            self::fail('The job should have stopped');
        } catch (JobExecutionAlreadyFinishedException $exception) {
            self::assertSame(BatchStatus::Failed, $exception->getStatus());
        }

        // Stopped when storing its progress, the items of the batch are written: its components are told it failed
        self::assertSame($expectedWritten, $written);
        self::assertSame($failed, $storage->retrieve('testing', '123456'), 'What was stored is kept');
        $reader->assertWasTerminatedWith(BatchStatus::Failed);
        $processor->assertWasTerminatedWith(BatchStatus::Failed);
        $writer->assertWasTerminatedWith(BatchStatus::Failed);
    }

    public static function endedElsewhere(): \Generator
    {
        yield 'Between two batches' => [\range(1, 10), [3, 4], [[1, 2], [3, 4]]];
        yield 'During the last batch' => [[1, 2, 3, 4, 5], [5], [[1, 2], [3, 4], [5]]];
    }

    private static function execution(): JobExecution
    {
        return JobExecution::createRoot('123456', 'testing', new InMemoryJobExecutionLogger(new SystemClock()));
    }

    public static function expand(): \Generator
    {
        yield [
            fn($item) => new ExpandProcessedItem(['fruit:' . $item, 'vegetable:' . $item]),
        ];
        yield [
            fn($item) => new ExpandProcessedItem(new ArrayIterator(['fruit:' . $item, 'vegetable:' . $item])),
        ];
        yield [
            function ($item) {
                $generator = function () use ($item) {
                    yield 'fruit:' . $item;
                    yield 'vegetable:' . $item;
                };

                return new ExpandProcessedItem($generator());
            },
        ];
    }
}

/**
 * An invalid entity, whose name is null: casting it to string throws.
 */
final class InvalidProduct implements \Stringable
{
    public string|null $name = null;

    public function __toString(): string
    {
        return $this->name;
    }
}
