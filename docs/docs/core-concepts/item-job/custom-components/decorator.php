<?php

declare(strict_types=1);

use Yokai\Batch\Job\Item\AbstractElementDecorator;
use Yokai\Batch\Job\Item\ItemReaderInterface;

final class LimitReader extends AbstractElementDecorator implements ItemReaderInterface
{
    public function __construct(
        private ItemReaderInterface $reader,
        private int $limit,
    ) {
    }

    public function read(): iterable
    {
        $count = 0;
        foreach ($this->reader->read() as $index => $item) {
            if ($count++ >= $this->limit) {
                return;
            }

            yield $index => $item;
        }
    }

    protected function getDecoratedElements(): iterable
    {
        // Everything returned here receives the job execution context,
        // and is initialized and terminated along with this reader.
        return [$this->reader];
    }
}

/** @var ItemReaderInterface $reader */
$limitedReader = new LimitReader($reader, 100);
