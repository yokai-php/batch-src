<?php

declare(strict_types=1);

use Yokai\Batch\Job\Item\ExpandProcessedItem;
use Yokai\Batch\Job\Item\ItemProcessorInterface;

final class OrderLinesProcessor implements ItemProcessorInterface
{
    public function process(mixed $item): mixed
    {
        // One read item is an order, and we want to write one item per order line.
        $lines = [];
        foreach ($item['lines'] as $line) {
            $lines[] = ['order' => $item['id']] + $line;
        }

        return new ExpandProcessedItem($lines);
    }
}
