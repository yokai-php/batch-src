<?php

declare(strict_types=1);

use Yokai\Batch\BatchStatus;
use Yokai\Batch\Job\Item\InitializableInterface;
use Yokai\Batch\Job\Item\ItemWriterInterface;
use Yokai\Batch\Job\Item\TerminableInterface;
use Yokai\Batch\Job\JobParametersAwareInterface;
use Yokai\Batch\Job\JobParametersAwareTrait;

final class CsvFileWriter implements ItemWriterInterface, InitializableInterface, TerminableInterface, JobParametersAwareInterface
{
    use JobParametersAwareTrait;

    private string $path;

    /**
     * @var resource
     */
    private $handle;

    public function initialize(): void
    {
        // Called once, before the first item is read.
        // The job parameters are already available here.
        // The file is written under a temporary name, until the job completes.
        $this->path = $this->jobParameters->get('outputFile');
        $handle = fopen($this->path . '.tmp', 'w');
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

    public function terminate(BatchStatus $status): void
    {
        // Called once, after the last batch has been written, or after the job failed.
        // Whatever happened, the file is closed.
        fclose($this->handle);

        if ($status->isSuccessful()) {
            rename($this->path . '.tmp', $this->path);
        } else {
            unlink($this->path . '.tmp');
        }
    }
}
