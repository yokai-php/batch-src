<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\OpenSpout\Writer;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Writer\AbstractWriterMultiSheets;
use OpenSpout\Writer\CSV\Options as CSVOptions;
use OpenSpout\Writer\CSV\Writer as CSVWriter;
use OpenSpout\Writer\ODS\Options as ODSOptions;
use OpenSpout\Writer\ODS\Writer as ODSWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Options as XLSXOptions;
use OpenSpout\Writer\XLSX\Writer as XLSXWriter;
use Throwable;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\BadMethodCallException;
use Yokai\Batch\Exception\RuntimeException;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Item\InitializableInterface;
use Yokai\Batch\Job\Item\ItemWriterInterface;
use Yokai\Batch\Job\Item\TerminableInterface;
use Yokai\Batch\Job\Item\Writer\Filesystem\PartialOutput;
use Yokai\Batch\Job\JobExecutionAwareInterface;
use Yokai\Batch\Job\JobExecutionAwareTrait;
use Yokai\Batch\Job\Parameters\JobParameterAccessorInterface;

/**
 * This {@see ItemWriterInterface} will write to CSV/ODS/XLSX file
 * and each item will written its own line.
 *
 * The file is closed whatever the outcome of the job.
 * When the job does not complete, the file is kept by default, with the items written so far.
 */
final class FlatFileWriter implements
    ItemWriterInterface,
    JobExecutionAwareInterface,
    InitializableInterface,
    TerminableInterface
{
    use JobExecutionAwareTrait;

    private WriterInterface|null $writer = null;
    private bool $headersAdded = false;
    private string $path;

    public function __construct(
        private JobParameterAccessorInterface $filePath,
        private CSVOptions|ODSOptions|XLSXOptions|null $options = null,
        private string|null $defaultSheet = null,
        /**
         * @var list<string>|null
         */
        private array|null $headers = null,
        /**
         * What to do with the file when the job does not complete.
         */
        private PartialOutput $onFailure = PartialOutput::Keep,
        /**
         * When not null, the file is written with this suffix (for instance ".partial"),
         * and renamed to its path only when the job completes.
         */
        private string|null $temporarySuffix = null,
    ) {
    }

    public function initialize(): void
    {
        /** @var string $path */
        $path = $this->filePath->get($this->jobExecution);
        $dir = \dirname($path);
        if (!@\is_dir($dir) && !@\mkdir($dir, 0777, true)) {
            throw new RuntimeException(\sprintf('Cannot create dir "%s".', $dir));
        }

        $extension = \strtolower(\pathinfo($path, PATHINFO_EXTENSION));
        $writer = match ($extension) {
            'csv' => new CSVWriter($this->options),
            'xlsx' => new XLSXWriter($this->options),
            'ods' => new ODSWriter($this->options),
            default => throw new UnsupportedTypeException('No writers supporting the given type: ' . $extension),
        };
        $writer->openToFile($path . $this->temporarySuffix);
        $this->writer = $writer;
        $this->path = $path;

        try {
            if ($writer instanceof AbstractWriterMultiSheets) {
                if ($this->defaultSheet !== null) {
                    $writer->getCurrentSheet()->setName($this->defaultSheet);
                } else {
                    $this->defaultSheet = $writer->getCurrentSheet()->getName();
                }
            }
        } catch (Throwable $exception) {
            // The item job does not terminate a component that failed to initialize: release the file now.
            $this->terminate(BatchStatus::Failed);

            throw $exception;
        }
    }

    public function write(iterable $items): void
    {
        $writer = $this->writer;
        if ($writer === null) {
            throw BadMethodCallException::itemComponentNotInitialized($this);
        }

        if (!$this->headersAdded) {
            $this->headersAdded = true;
            if ($this->headers !== null) {
                $writer->addRow(Row::fromValues($this->headers));
            }
        }

        foreach ($items as $row) {
            if ($row instanceof WriteToSheetItem) {
                $this->changeSheet($row->getSheet());
                $row = $row->getItem();
            } elseif ($this->defaultSheet !== null) {
                $this->changeSheet($this->defaultSheet);
            }
            if (\is_array($row)) {
                $row = self::rowFromValues($row);
            }
            if (!$row instanceof Row) {
                throw UnexpectedValueException::type('array|' . Row::class, $row);
            }

            $writer->addRow($row);
        }
    }

    public function terminate(BatchStatus $status): void
    {
        $writer = $this->writer;
        if ($writer === null) {
            if ($status->isSuccessful()) {
                throw BadMethodCallException::itemComponentNotInitialized($this);
            }

            return;
        }

        $this->writer = null;
        $this->headersAdded = false;
        $writer->close();

        $writtenPath = $this->path . $this->temporarySuffix;
        if ($status->isSuccessful()) {
            if ($writtenPath !== $this->path && !@\rename($writtenPath, $this->path)) {
                // the job will fail because of this error
                if ($this->onFailure === PartialOutput::Delete) {
                    @\unlink($writtenPath);
                }

                throw new RuntimeException(\sprintf('Cannot rename %s to %s.', $writtenPath, $this->path));
            }

            return;
        }

        if ($this->onFailure === PartialOutput::Delete && !@\unlink($writtenPath) && \file_exists($writtenPath)) {
            throw new RuntimeException(\sprintf('Cannot delete %s.', $writtenPath));
        }
    }

    /**
     * @param array<mixed> $values
     */
    private static function rowFromValues(array $values): Row
    {
        $cells = [];
        foreach ($values as $value) {
            if (
                $value !== null
                && !\is_scalar($value)
                && !$value instanceof \DateTimeInterface
                && !$value instanceof \DateInterval
            ) {
                throw UnexpectedValueException::type('scalar|DateTimeInterface|DateInterval|null', $value);
            }
            $cells[] = $value;
        }

        return Row::fromValues($cells);
    }

    private function changeSheet(string $name): void
    {
        if (!$this->writer instanceof AbstractWriterMultiSheets) {
            return;
        }

        foreach ($this->writer->getSheets() as $sheet) {
            if ($sheet->getName() === $name) {
                $this->writer->setCurrentSheet($sheet);

                return;
            }
        }

        $sheet = $this->writer->addNewSheetAndMakeItCurrent();
        $sheet->setName($name);
    }
}
