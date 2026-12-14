<?php

declare(strict_types=1);

namespace Yokai\Batch\Job\Item;

use Throwable;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\JobExecutionStoppedException;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Item\Exception\SkipItemException;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Summary;

/**
 * This job is at the very center of batch processing.
 * It is built on an ETL (@link https://en.wikipedia.org/wiki/Extract,_transform,_load)
 * architecture, with decoupled and reusable components.
 *
 * Items are Extracted using an {@see ItemReaderInterface}.
 * Then Transformed using an {@see ItemProcessorInterface}.
 * And finally Loaded using an {@see ItemWriterInterface}.
 *
 * Its progress is stored by a {@see JobExecutionTicker}: at most once per interval of time,
 * and always after the last batch.
 * When a stop was requested, it stops after the batch during which the ticker learns it,
 * once every item read so far is written: its components are terminated with the Stopped status.
 */
final class ItemJob implements JobInterface
{
    use ElementConfiguratorTrait;

    /**
     * @var list<object>
     */
    private array $elements;

    public function __construct(
        private int $batchSize,
        private ItemReaderInterface $reader,
        private ItemProcessorInterface $processor,
        private ItemWriterInterface $writer,
        private JobExecutionTicker $ticker,
    ) {
        $this->elements = [$reader, $processor, $writer];
    }

    final public function execute(JobExecution $jobExecution): void
    {
        $this->initializeElements($this->elements, $jobExecution);

        try {
            $outcome = $this->processItems($jobExecution);
        } catch (Throwable $exception) {
            $this->terminateElements($this->elements, BatchStatus::Failed, $jobExecution);

            throw $exception;
        }

        $this->terminateElements($this->elements, $outcome, $jobExecution);

        if ($outcome === BatchStatus::Stopped) {
            throw new JobExecutionStoppedException($jobExecution);
        }
    }

    /**
     * Read, process and write every item, or the items read until the job learns that a stop was requested.
     *
     * @return BatchStatus How the item job ended, given to {@see TerminableInterface::terminate()}.
     */
    private function processItems(JobExecution $jobExecution): BatchStatus
    {
        $summary = $jobExecution->getSummary();
        $logger = $jobExecution->getLogger();

        $batch = new ItemBatch();
        foreach ($this->reader->read() as $readIndex => $readItem) {
            if (!\is_string($readIndex) && !\is_int($readIndex)) {
                throw UnexpectedValueException::type(
                    'string|int',
                    $readIndex,
                    'The item reader must yield int or string keys, the index of each item',
                );
            }

            $summary->increment('read');

            try {
                $processedItem = $this->processor->process($readItem);
            } catch (SkipItemException $exception) {
                $summary->increment('skipped');
                $logger->debug(
                    \sprintf('Skipping item %s.', $readIndex),
                    $exception->getContext() + ['item' => $exception->getItem()],
                );

                $cause = $exception->getCause();
                if ($cause !== null) {
                    $cause->report($jobExecution, $readIndex, $exception->getItem());
                }

                continue;
            }

            $summary->increment('processed');

            // Every item to write keeps the index of the item read, expanded items included
            $written = false;
            foreach ($this->getItemsToWrite($processedItem) as $item) {
                $batch->add($readIndex, $item);

                if (\count($batch) % $this->batchSize === 0) {
                    $this->write($batch, $summary);
                    $batch = new ItemBatch();
                    $written = true;
                }
            }

            // Between two items read, never in the middle of the items expanded from one item
            if ($written) {
                try {
                    $this->ticker->tick($jobExecution);
                } catch (JobExecutionStoppedException) {
                    // A stop was requested: the items expanded from the last item read that are left are written
                    $this->write($batch, $summary);

                    return BatchStatus::Stopped;
                }
            }
        }

        $this->write($batch, $summary);

        // The progress is always stored after the last batch, even if it was stored a moment ago.
        // Every item was written: the job completes, even if a stop was requested meanwhile.
        $this->ticker->tick($jobExecution, force: true, stoppable: false);

        return BatchStatus::Completed;
    }

    /**
     * Write a batch, unless it is empty.
     */
    private function write(ItemBatch $batch, Summary $summary): void
    {
        // Counted before writing: the writer may change the batch
        $writeCount = \count($batch);
        if ($writeCount > 0) {
            $this->writer->write($batch);
            $summary->increment('write', $writeCount);
        }
    }

    /**
     * Analyse processed item to determine the items to write.
     *
     * @return iterable<mixed>
     */
    protected function getItemsToWrite(mixed $processedItem): iterable
    {
        if ($processedItem instanceof ExpandProcessedItem) {
            return $processedItem;
        }

        return [$processedItem];
    }
}
