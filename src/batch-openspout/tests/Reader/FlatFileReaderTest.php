<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\OpenSpout\Reader;

use Generator;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Reader\CSV\Options as CSVOptions;
use OpenSpout\Reader\ODS\Options as ODSOptions;
use OpenSpout\Reader\XLSX\Options as XLSXOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Bridge\OpenSpout\Reader\FlatFileReader;
use Yokai\Batch\Bridge\OpenSpout\Reader\HeaderStrategy;
use Yokai\Batch\Bridge\OpenSpout\Reader\SheetFilter;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Tests\Bridge\OpenSpout\OpenSpoutCompat;

final class FlatFileReaderTest extends TestCase
{
    #[DataProvider('sets')]
    public function testRead(
        string $file,
        object|null $options,
        callable|null $sheetFilter,
        callable|null $headers,
        array $expected,
    ): void {
        $jobExecution = JobExecution::createRoot('123456789', 'parent', new NullJobExecutionLogger());
        $reader = new FlatFileReader(
            new StaticValueParameterAccessor($file),
            $options,
            $sheetFilter ? $sheetFilter() : null,
            $headers ? $headers() : null,
        );
        $reader->setJobExecution($jobExecution);

        /** @var \Iterator $got */
        $got = $reader->read();
        self::assertInstanceOf(\Iterator::class, $got);
        self::assertSame($expected, \iterator_to_array($got, false));
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('indexes')]
    public function testIndexIsTheRankOfTheRow(
        string $file,
        SheetFilter $sheetFilter,
        HeaderStrategy $headers,
        array $expected,
    ): void {
        $reader = new FlatFileReader(new StaticValueParameterAccessor($file), null, $sheetFilter, $headers);
        $reader->setJobExecution(JobExecution::createRoot('123456789', 'parent', new NullJobExecutionLogger()));

        $indexes = [];
        foreach ($reader->read() as $index => $item) {
            $indexes[] = $index;
        }

        self::assertSame($expected, $indexes);
    }

    public static function indexes(): Generator
    {
        foreach (['csv', 'ods', 'xlsx'] as $type) {
            $file = __DIR__ . '/fixtures/sample.' . $type;
            yield $type . ' without header' => [$file, SheetFilter::all(), HeaderStrategy::none(), [1, 2, 3, 4]];
            yield $type . ' with header' => [$file, SheetFilter::all(), HeaderStrategy::combine(), [2, 3, 4]];
        }
        // OpenSpout skips empty rows: the index is the rank among non-empty rows, not the line number (5 for Jack)
        yield 'csv with empty rows' => [
            __DIR__ . '/fixtures/empty-rows.csv',
            SheetFilter::all(),
            HeaderStrategy::combine(),
            [2, 3],
        ];
        foreach (['ods', 'xlsx'] as $type) {
            yield $type . ' with many sheets' => [
                __DIR__ . '/fixtures/multi-tabs.' . $type,
                SheetFilter::all(),
                HeaderStrategy::combine(),
                [2, 3, 4, 2, 3, 4],
            ];
        }
    }

    #[DataProvider('files')]
    public function testCloseFileWhenReadingStopsBeforeTheEnd(string $file): void
    {
        $streams = \count(\get_resources('stream'));
        $reader = new FlatFileReader(new StaticValueParameterAccessor($file));
        $reader->setJobExecution(JobExecution::createRoot('123456789', 'parent', new NullJobExecutionLogger()));

        /** @var \Generator $items */
        $items = $reader->read();
        self::assertSame(['firstName', 'lastName'], $items->current());

        // Non-regression: what happens when the job fails, the item job forgets the reader generator.
        // PHP would close the file of a destroyed generator anyway, the reader also does it in a finally block.
        unset($items);
        // OpenSpout keeps the stream of the ODS/XLSX sheet being read in a reference cycle, even once closed
        \gc_collect_cycles();
        self::assertCount($streams, \get_resources('stream'));
    }

    public static function files(): Generator
    {
        yield 'csv' => [__DIR__ . '/fixtures/sample.csv'];
        yield 'ods' => [__DIR__ . '/fixtures/sample.ods'];
        yield 'xlsx' => [__DIR__ . '/fixtures/sample.xlsx'];
    }

    public static function sets(): Generator
    {
        $csv = __DIR__ . '/fixtures/sample.csv';
        $ods = __DIR__ . '/fixtures/sample.ods';
        $xlsx = __DIR__ . '/fixtures/sample.xlsx';

        // first line is not header
        $expected = [
            ['firstName', 'lastName'],
            ['John', 'Doe'],
            ['Jane', 'Doe'],
            ['Jack', 'Doe'],
        ];
        foreach ([$csv, $ods, $xlsx] as $file) {
            yield [
                $file,
                null,
                null,
                fn() => HeaderStrategy::none(),
                $expected,
            ];
        }

        // first line is header and should be skipped
        $expected = [
            ['John', 'Doe'],
            ['Jane', 'Doe'],
            ['Jack', 'Doe'],
        ];
        foreach ([$csv, $ods, $xlsx] as $file) {
            yield [
                $file,
                null,
                null,
                fn() => HeaderStrategy::skip(),
                $expected,
            ];
        }

        // first line is header and should be skipped, but headers is provided with static value
        $expected = [
            ['prenom' => 'John', 'nom' => 'Doe'],
            ['prenom' => 'Jane', 'nom' => 'Doe'],
            ['prenom' => 'Jack', 'nom' => 'Doe'],
        ];
        foreach ([$csv, $ods, $xlsx] as $file) {
            yield [
                $file,
                null,
                null,
                fn() => HeaderStrategy::skip(['prenom', 'nom']),
                $expected,
            ];
        }

        // first line is header and should be skipped
        $expected = [
            ['firstName' => 'John', 'lastName' => 'Doe'],
            ['firstName' => 'Jane', 'lastName' => 'Doe'],
            ['firstName' => 'Jack', 'lastName' => 'Doe'],
        ];
        foreach ([$csv, $ods, $xlsx] as $file) {
            yield [
                $file,
                null,
                null,
                fn() => HeaderStrategy::combine(),
                $expected,
            ];
        }

        // non-standard CSV (delimiter and enclosure changed) encoded in ISO-8859
        yield [
            __DIR__ . '/fixtures/iso-8859-1.csv',
            OpenSpoutCompat::options(
                CSVOptions::class,
                ['FIELD_DELIMITER' => ';', 'FIELD_ENCLOSURE' => '|', 'ENCODING' => 'ISO-8859-1'],
            ),
            null,
            null,
            [
                ['Gérard', 'À peu près'],
                ['Benoît', 'Bien-être'],
                ['Gaëlle', 'Ça va'],
            ],
        ];

        // change files to multi tab
        $ods = __DIR__ . '/fixtures/multi-tabs.ods';
        $xlsx = __DIR__ . '/fixtures/multi-tabs.xlsx';

        // multi-tab files, 1st tab
        $expected = [
            ['firstName' => 'John', 'lastName' => 'Doe'],
            ['firstName' => 'Jane', 'lastName' => 'Doe'],
            ['firstName' => 'Jack', 'lastName' => 'Doe'],
        ];
        foreach ([$ods, $xlsx] as $file) {
            yield [
                $file,
                null,
                fn() => SheetFilter::indexIs(0),
                fn() => HeaderStrategy::combine(),
                $expected,
            ];
        }

        // multi-tab files, tab "Français"
        $expected = [
            ['prénom' => 'Jean', 'nom' => 'Bon'],
            ['prénom' => 'Jeanne', 'nom' => 'Aimar'],
            ['prénom' => 'Jacques', 'nom' => 'Ouzi'],
        ];
        foreach ([$ods, $xlsx] as $file) {
            yield [
                $file,
                null,
                fn() => SheetFilter::nameIs('Français'),
                fn() => HeaderStrategy::combine(),
                $expected,
            ];
        }

        // multi-tab files, all tabs
        $expected = [
            ['firstName' => 'John', 'lastName' => 'Doe'],
            ['firstName' => 'Jane', 'lastName' => 'Doe'],
            ['firstName' => 'Jack', 'lastName' => 'Doe'],
            ['prénom' => 'Jean', 'nom' => 'Bon'],
            ['prénom' => 'Jeanne', 'nom' => 'Aimar'],
            ['prénom' => 'Jacques', 'nom' => 'Ouzi'],
        ];
        foreach ([$ods, $xlsx] as $file) {
            yield [
                $file,
                null,
                fn() => SheetFilter::all(),
                fn() => HeaderStrategy::combine(),
                $expected,
            ];
        }
    }

    public function testReadWrongLineSize(): void
    {
        $file = __DIR__ . '/fixtures/wrong-line-size.csv';
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'parent',
            new InMemoryJobExecutionLogger(new SystemClock()),
        );
        $reader = new FlatFileReader(
            new StaticValueParameterAccessor($file),
            null,
            null,
            HeaderStrategy::combine(),
        );
        $reader->setJobExecution($jobExecution);

        /** @var \Iterator $result */
        $result = $reader->read();
        self::assertInstanceOf(\Iterator::class, $result);
        // The index of an item is its row number, as in the warning
        self::assertSame(
            [
                2 => ['firstName' => 'John', 'lastName' => 'Doe'],
                4 => ['firstName' => 'Jack', 'lastName' => 'Doe'],
            ],
            \iterator_to_array($result),
        );

        self::assertSame(
            'Expecting row 3 to have exactly 2 columns(s), but got 3.',
            $jobExecution->getWarnings()[0]->getMessage(),
        );
        self::assertSame(
            // The default warning policy reduces the context: arrays are encoded in JSON
            ['headers' => '["firstName","lastName"]', 'row' => '["Jane","Doe","too much data"]'],
            $jobExecution->getWarnings()[0]->getContext(),
        );
        // Not about an item (the row number is in the message): the warning is logged with its message only
        self::assertStringEndsWith(
            'WARNING: Expecting row 3 to have exactly 2 columns(s), but got 3. []' . \PHP_EOL,
            $jobExecution->getLogger()->getLogsContent(),
        );
    }

    public function testUnsupportedType(): void
    {
        $this->expectException(UnsupportedTypeException::class);
        $this->expectExceptionMessage('No readers supporting the given type: txt');

        $reader = new FlatFileReader(new StaticValueParameterAccessor(__DIR__ . '/fixtures/sample.txt'));
        $reader->setJobExecution(JobExecution::createRoot('123456789', 'parent', new NullJobExecutionLogger()));

        \iterator_to_array($reader->read());
    }

    #[DataProvider('wrongOptions')]
    public function testWrongOptions(string $file, object $options): void
    {
        $this->expectException(\TypeError::class);

        $jobExecution = JobExecution::createRoot('123456789', 'parent', new NullJobExecutionLogger());
        $reader = new FlatFileReader(new StaticValueParameterAccessor($file), $options);
        $reader->setJobExecution($jobExecution);

        \iterator_to_array($reader->read());
    }

    public static function wrongOptions(): \Generator
    {
        // with CSV file, CSVOptions is expected
        yield [__DIR__ . '/fixtures/sample.csv', new XLSXOptions()];
        yield [__DIR__ . '/fixtures/sample.csv', new ODSOptions()];

        // with ODS file, ODSOptions is expected
        yield [__DIR__ . '/fixtures/sample.ods', new CSVOptions()];
        yield [__DIR__ . '/fixtures/sample.ods', new XLSXOptions()];

        // with XLSX file, XLSXOptions is expected
        yield [__DIR__ . '/fixtures/sample.xlsx', new CSVOptions()];
        yield [__DIR__ . '/fixtures/sample.xlsx', new ODSOptions()];
    }
}
