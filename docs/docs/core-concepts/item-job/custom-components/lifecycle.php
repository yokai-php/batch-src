<?php

declare(strict_types=1);

use Yokai\Batch\Job\Item\FlushableInterface;
use Yokai\Batch\Job\Item\InitializableInterface;
use Yokai\Batch\Job\Item\ItemWriterInterface;
use Yokai\Batch\Job\JobParametersAwareInterface;
use Yokai\Batch\Job\JobParametersAwareTrait;

class CsvFileWriter implements ItemWriterInterface, InitializableInterface, FlushableInterface, JobParametersAwareInterface
{
    use JobParametersAwareTrait;

    /**
     * @var resource
     */
    private $handle;

    public function initialize(): void
    {
        // Called once, before the first item is read.
        // The job parameters are already available here.
        $handle = fopen($this->jobParameters->get('outputFile'), 'w');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the output file.');
        }

        $this->handle = $handle;
    }

    public function write(iterable $items): void
    {
        foreach ($items as $item) {
            fputcsv($this->handle, $item, escape: '');
        }
    }

    public function flush(): void
    {
        // Called once, after the last batch has been written.
        fclose($this->handle);
    }
}
