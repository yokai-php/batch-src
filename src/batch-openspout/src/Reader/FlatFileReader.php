<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\OpenSpout\Reader;

use Generator;
use OpenSpout\Common\Entity\Comment\TextRun;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Reader\CSV\Options as CSVOptions;
use OpenSpout\Reader\CSV\Reader as CSVReader;
use OpenSpout\Reader\ODS\Options as ODSOptions;
use OpenSpout\Reader\ODS\Reader as ODSReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Options as XLSXOptions;
use OpenSpout\Reader\XLSX\Reader as XLSXReader;
use Yokai\Batch\Bridge\OpenSpout\Exception\InvalidRowSizeException;
use Yokai\Batch\Job\Item\ItemReaderInterface;
use Yokai\Batch\Job\JobExecutionAwareInterface;
use Yokai\Batch\Job\JobExecutionAwareTrait;
use Yokai\Batch\Job\Parameters\JobParameterAccessorInterface;
use Yokai\Batch\Warning;

/**
 * This {@see ItemReaderInterface} will read from CSV/ODS/XLSX file
 * and return each line as an array.
 * The index of each item is the rank of its row among the non-empty rows of the sheet, header included,
 * starting at 1, as in the warnings of this reader: it is the row number when the sheet has no empty row.
 * The first item is at index 2 when the first row is a header.
 * Reading several sheets, an index is found once per sheet.
 */
final class FlatFileReader implements
    ItemReaderInterface,
    JobExecutionAwareInterface
{
    use JobExecutionAwareTrait;

    private SheetFilter $sheetFilter;
    private HeaderStrategy $headerStrategy;

    public function __construct(
        private JobParameterAccessorInterface $filePath,
        private CSVOptions|ODSOptions|XLSXOptions|null $options = null,
        SheetFilter|null $sheetFilter = null,
        HeaderStrategy|null $headerStrategy = null,
    ) {
        $this->sheetFilter = $sheetFilter ?? SheetFilter::all();
        $this->headerStrategy = $headerStrategy ?? HeaderStrategy::none();
    }

    public function read(): iterable
    {
        /** @var string $path */
        $path = $this->filePath->get($this->jobExecution);
        $extension = \strtolower(\pathinfo($path, PATHINFO_EXTENSION));
        $reader = match ($extension) {
            'csv' => new CSVReader($this->options),
            'xlsx' => new XLSXReader($this->options),
            'ods' => new ODSReader($this->options),
            default => throw new UnsupportedTypeException('No readers supporting the given type: ' . $extension),
        };

        $reader->open($path);

        try {
            foreach ($this->rows($reader) as $rowIndex => $row) {
                try {
                    $item = $this->headerStrategy->process($row, $rowIndex === 1);
                } catch (InvalidRowSizeException $exception) {
                    $this->jobExecution->addWarning(
                        new Warning(
                            \sprintf(
                                'Expecting row %s to have exactly %d columns(s), but got %d.',
                                $rowIndex,
                                \count($exception->getHeaders()),
                                \count($exception->getRow()),
                            ),
                            [],
                            ['headers' => $exception->getHeaders(), 'row' => $exception->getRow()],
                        ),
                    );

                    continue;
                }

                if ($item === null) {
                    continue;
                }

                // The rank of the row among the non-empty rows of the sheet, as in warnings
                yield $rowIndex => $item;
            }
        } finally {
            // Also runs when the generator is destroyed before its end, for instance when the job fails.
            $reader->close();
        }
    }

    /**
     * Since openspout/openspout 5.0, cells may also contain rich text (a list of {@see TextRun}).
     *
     * @return Generator<int, array<int, null|bool|string|int|float|\DateTimeInterface|\DateInterval|array<TextRun>>>
     */
    private function rows(ReaderInterface $reader): Generator
    {
        foreach ($reader->getSheetIterator() as $sheet) {
            if (!$this->sheetFilter->accepts($sheet)) {
                continue;
            }
            /** @var int $rowIndex */
            /** @var Row $row */
            foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                yield $rowIndex => $row->toArray();
            }
        }
    }
}
