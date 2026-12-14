<?php

declare(strict_types=1);

namespace Yokai\Batch\Job\Item;

use Countable;
use Generator;
use IteratorAggregate;

/**
 * A batch of items, given by {@see ItemJob} to {@see ItemWriterInterface::write()}.
 *
 * Iterating over it yields each item, with the index the item had in the {@see ItemReaderInterface} as key.
 * Unlike an array, an index may appear several times:
 * every item of an {@see ExpandProcessedItem} has the index of the item read,
 * and nothing prevents a reader from yielding the same index twice.
 *
 * It can be iterated over as many times as needed.
 * Use {@see ItemBatch::items()}, or iterator_to_array($items, false), to get a list of the items:
 * iterator_to_array($items) would only keep the last item of each index.
 *
 * @implements IteratorAggregate<int|string, mixed>
 */
final class ItemBatch implements IteratorAggregate, Countable
{
    /**
     * @var list<int|string>
     */
    private array $indexes = [];

    /**
     * @var list<mixed>
     */
    private array $items = [];

    /**
     * Builds a batch from items, using their position (0, 1, 2...) as index.
     * Keys of the provided iterable are ignored.
     *
     * @param iterable<mixed> $items
     */
    public static function fromList(iterable $items): self
    {
        $batch = new self();
        $position = 0;
        foreach ($items as $item) {
            $batch->add($position++, $item);
        }

        return $batch;
    }

    /**
     * Adds an item at the end of the batch.
     *
     * @param int|string $index The index of the item in the reader
     */
    public function add(int|string $index, mixed $item): void
    {
        $this->indexes[] = $index;
        $this->items[] = $item;
    }

    /**
     * @return Generator<int|string, mixed>
     */
    public function getIterator(): Generator
    {
        foreach ($this->items as $position => $item) {
            yield $this->indexes[$position] => $item;
        }
    }

    public function count(): int
    {
        return \count($this->items);
    }

    /**
     * The items of the batch, in order.
     *
     * @return list<mixed>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * The index of each item of the batch, in the same order as {@see ItemBatch::items()}.
     *
     * @return list<int|string>
     */
    public function indexes(): array
    {
        return $this->indexes;
    }
}
