<?php

declare(strict_types=1);

use Yokai\Batch\JobExecution;
use Yokai\Batch\Job\Item\Exception\SkipItemCauseInterface;
use Yokai\Batch\Job\Item\Exception\SkipItemException;
use Yokai\Batch\Job\Item\ItemProcessorInterface;
use Yokai\Batch\Warning;

class SkipItemOnUnknownCountry implements SkipItemCauseInterface
{
    public function __construct(
        private string $country,
    ) {
    }

    public function report(JobExecution $execution, int|string $index, mixed $item): void
    {
        $execution->getSummary()->increment('unknown_country');
        $execution->addWarning(
            new Warning(
                'Unknown country "%country%".',
                ['%country%' => $this->country],
                $execution->describeSkippedItem($index, $item),
            ),
        );
    }
}

class CountryProcessor implements ItemProcessorInterface
{
    public function process(mixed $item): mixed
    {
        if (!in_array($item['country'], ['FR', 'BE'], true)) {
            throw new SkipItemException($item, new SkipItemOnUnknownCountry($item['country']));
        }

        return $item;
    }
}
