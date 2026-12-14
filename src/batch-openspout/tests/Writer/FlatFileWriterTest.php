<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\OpenSpout\Writer;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Writer\CSV\Options as CSVOptions;
use OpenSpout\Writer\Exception\InvalidSheetNameException;
use OpenSpout\Writer\ODS\Options as ODSOptions;
use OpenSpout\Writer\XLSX\Options as XLSXOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Bridge\OpenSpout\Writer\FlatFileWriter;
use Yokai\Batch\Bridge\OpenSpout\Writer\WriteToSheetItem;
use Yokai\Batch\Exception\BadMethodCallException;
use Yokai\Batch\Exception\RuntimeException;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Item\Writer\Filesystem\PartialOutput;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Tests\Bridge\OpenSpout\OpenSpoutCompat;

final class FlatFileWriterTest extends TestCase
{
    private const WRITE_DIR = ARTIFACT_DIR . '/openspout-flat-file-writer';

    #[DataProvider('sets')]
    public function testWrite(
        string $filename,
        object|null $options,
        string|null $defaultSheet,
        array|null $headers,
        iterable $itemsToWrite,
        string $expectedContent,
    ): void {
        $file = self::WRITE_DIR . '/' . $filename;
        self::assertFileDoesNotExist($file);

        $writer = new FlatFileWriter(new StaticValueParameterAccessor($file), $options, $defaultSheet, $headers);
        $writer->setJobExecution(JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger()));

        $writer->initialize();
        $writer->write($itemsToWrite);
        $writer->terminate(BatchStatus::Completed);

        self::assertFileContents($file, $expectedContent);
    }

    public static function sets(): \Generator
    {
        $headers = ['firstName', 'lastName'];
        $items = [
            ['John', 'Doe'],
            ['Jane', 'Doe'],
            ['Jack', 'Doe'],
        ];
        $contentWithoutHeader = <<<CSV
John,Doe
Jane,Doe
Jack,Doe
CSV;
        $contentWithHeader = <<<CSV
firstName,lastName
John,Doe
Jane,Doe
Jack,Doe
CSV;

        foreach (self::types() as [$type]) {
            yield [
                "no-header.$type",
                null,
                null,
                null,
                $items,
                $contentWithoutHeader,
            ];
            yield [
                "with-header.$type",
                null,
                null,
                $headers,
                $items,
                $contentWithHeader,
            ];
        }

        $options = OpenSpoutCompat::options(CSVOptions::class, ['FIELD_DELIMITER' => ';', 'FIELD_ENCLOSURE' => '|']);
        $content = <<<CSV
John;Doe
Jane;Doe
Jack;Doe
CSV;
        yield [
            "custom.csv",
            $options,
            null,
            null,
            $items,
            $content,
        ];

        $style = OpenSpoutCompat::style([
            'fontBold' => true,
            'fontSize' => 15,
            'fontColor' => Color::BLUE,
            'shouldWrapText' => true,
            'cellAlignment' => CellAlignment::RIGHT,
            'backgroundColor' => Color::YELLOW,
        ]);

        yield [
            "total-style.xlsx",
            OpenSpoutCompat::writerOptionsWithStyle(XLSXOptions::class, $style),
            'Sheet1 with styles',
            null,
            $items,
            $contentWithoutHeader,
        ];
        yield [
            "total-style.ods",
            OpenSpoutCompat::writerOptionsWithStyle(ODSOptions::class, $style),
            'Sheet1 with styles',
            null,
            $items,
            $contentWithoutHeader,
        ];

        $blue = OpenSpoutCompat::style(['fontBold' => true, 'fontColor' => Color::BLUE]);
        $red = OpenSpoutCompat::style(['fontBold' => true, 'fontColor' => Color::RED]);
        $green = OpenSpoutCompat::style(['fontBold' => true, 'fontColor' => Color::GREEN]);
        $styledItems = [
            OpenSpoutCompat::row(['John', 'Doe'], $blue),
            OpenSpoutCompat::row(['Jane', 'Doe'], $red),
            OpenSpoutCompat::row(['Jack', 'Doe'], $green),
        ];
        yield [
            "partial-style.xlsx",
            null,
            null,
            null,
            $styledItems,
            $contentWithoutHeader,
        ];
        yield [
            "partial-style.ods",
            null,
            null,
            null,
            $styledItems,
            $contentWithoutHeader,
        ];
    }

    #[DataProvider('types')]
    public function testWriteInvalidItem(string $type): void
    {
        $this->expectException(UnexpectedValueException::class);

        $file = self::WRITE_DIR . '/invalid-item.' . $type;
        $writer = new FlatFileWriter(new StaticValueParameterAccessor($file));
        $writer->setJobExecution(JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger()));

        $writer->initialize();
        $writer->write([true]); // writer accept collection of array or \OpenSpout\Common\Entity\Row
    }

    #[DataProvider('types')]
    public function testWriteInvalidCellValue(string $type): void
    {
        $this->expectException(UnexpectedValueException::class);

        $file = self::WRITE_DIR . '/invalid-cell-value.' . $type;
        $writer = new FlatFileWriter(new StaticValueParameterAccessor($file));
        $writer->setJobExecution(JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger()));

        $writer->initialize();
        $writer->write([['valid', ['invalid']]]);
    }

    #[DataProvider('types')]
    public function testCannotCreateFile(string $type): void
    {
        $this->expectException(RuntimeException::class);

        $file = '/path/to/a/dir/that/do/not/exists/and/not/creatable/file.' . $type;
        $writer = new FlatFileWriter(new StaticValueParameterAccessor($file));
        $writer->setJobExecution(JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger()));

        $writer->initialize();
    }

    public function testUnsupportedType(): void
    {
        $this->expectException(UnsupportedTypeException::class);
        $this->expectExceptionMessage('No writers supporting the given type: txt');

        $writer = new FlatFileWriter(new StaticValueParameterAccessor(self::WRITE_DIR . '/unsupported-type.txt'));
        $writer->setJobExecution(JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger()));

        $writer->initialize();
    }

    #[DataProvider('types')]
    public function testShouldInitializeBeforeWrite(string $type): void
    {
        $this->expectException(BadMethodCallException::class);

        $file = self::WRITE_DIR . '/should-initialize-before-write.' . $type;
        $writer = new FlatFileWriter(new StaticValueParameterAccessor($file));
        $writer->write([true]);
    }

    #[DataProvider('types')]
    public function testShouldInitializeBeforeTerminate(string $type): void
    {
        $this->expectException(BadMethodCallException::class);

        $file = self::WRITE_DIR . '/should-initialize-before-terminate.' . $type;
        $writer = new FlatFileWriter(new StaticValueParameterAccessor($file));
        $writer->terminate(BatchStatus::Completed);
    }

    public static function types(): \Generator
    {
        yield ['csv'];
        yield ['ods'];
        yield ['xlsx'];
    }

    #[DataProvider('multipleSheets')]
    public function testWriteMultipleSheets(string $type, string|null $defaultSheet): void
    {
        $file = self::WRITE_DIR . '/multiple-sheets.' . $type;
        self::assertFileDoesNotExist($file);

        $writer = new FlatFileWriter(new StaticValueParameterAccessor($file), null, $defaultSheet);
        $writer->setJobExecution(JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger()));

        $writer->initialize();
        $writer->write([
            WriteToSheetItem::array('English', ['John', 'Doe']),
            WriteToSheetItem::array('Français', ['Jean', 'Aimar'], OpenSpoutCompat::style(['fontBold' => true])),
            WriteToSheetItem::row('English', Row::fromValues(['Jack', 'Doe'])),
            WriteToSheetItem::row('Français', Row::fromValues(['Jacques', 'Ouzi'])),
        ]);
        $writer->terminate(BatchStatus::Completed);

        if ($type === 'csv') {
            self::assertFileContents($file, <<<CSV
            John,Doe
            Jean,Aimar
            Jack,Doe
            Jacques,Ouzi
            CSV);
        } else {
            self::assertSheetContents($file, 'English', <<<CSV
            John,Doe
            Jack,Doe
            CSV);
            self::assertSheetContents($file, 'Français', <<<CSV
            Jean,Aimar
            Jacques,Ouzi
            CSV);
        }
    }

    public static function multipleSheets(): \Generator
    {
        yield ['csv', null];
        yield ['xlsx', 'English'];
        yield ['ods', 'English'];
    }

    #[DataProvider('wrongOptions')]
    public function testWrongOptions(string $type, object $options): void
    {
        $this->expectException(\TypeError::class);

        $file = self::WRITE_DIR . '/should-initialize-before-flush.' . $type;
        $jobExecution = JobExecution::createRoot('123456789', 'parent', new NullJobExecutionLogger());
        $reader = new FlatFileWriter(new StaticValueParameterAccessor($file), $options);
        $reader->setJobExecution($jobExecution);
        $reader->initialize();
    }

    public static function wrongOptions(): \Generator
    {
        // with CSV file, CSVOptions is expected
        yield ['csv', new XLSXOptions()];
        yield ['csv', new ODSOptions()];

        // with ODS file, ODSOptions is expected
        yield ['ods', new CSVOptions()];
        yield ['ods', new XLSXOptions()];

        // with XLSX file, XLSXOptions is expected
        yield ['xlsx', new CSVOptions()];
        yield ['xlsx', new ODSOptions()];
    }

    #[DataProvider('typesAndUnsuccessfulStatuses')]
    public function testCloseAndKeepFileWhenJobDoesNotComplete(string $type, BatchStatus $status): void
    {
        $file = self::WRITE_DIR . '/keep-' . $status->name . '.' . $type;
        $streams = \count(\get_resources('stream'));

        $writer = self::writer($file);
        $writer->write([['John', 'Doe'], ['Jane', 'Doe']]);
        $writer->terminate($status);

        self::assertCount($streams, \get_resources('stream'), 'Every file was closed');
        self::assertFileContents($file, <<<CSV
        firstName,lastName
        John,Doe
        Jane,Doe
        CSV);
    }

    #[DataProvider('typesAndUnsuccessfulStatuses')]
    public function testDeleteFileWhenJobDoesNotComplete(string $type, BatchStatus $status): void
    {
        $file = self::WRITE_DIR . '/delete-' . $status->name . '.' . $type;
        $streams = \count(\get_resources('stream'));

        $writer = self::writer($file, PartialOutput::Delete);
        $writer->write([['John', 'Doe']]);
        self::assertFileExists($file);
        $writer->terminate($status);

        self::assertCount($streams, \get_resources('stream'), 'Every file was closed');
        self::assertFileDoesNotExist($file);
    }

    #[DataProvider('types')]
    public function testDeleteFileOnlyWhenJobDoesNotComplete(string $type): void
    {
        $file = self::WRITE_DIR . '/delete-completed.' . $type;

        $writer = self::writer($file, PartialOutput::Delete);
        $writer->write([['John', 'Doe']]);
        $writer->terminate(BatchStatus::Completed);

        self::assertFileContents($file, 'John,Doe');
    }

    #[DataProvider('types')]
    public function testRenameTemporaryFileWhenJobCompletes(string $type): void
    {
        $file = self::WRITE_DIR . '/temporary-completed.' . $type;

        $writer = self::writer($file, PartialOutput::Keep, '.partial');
        $writer->write([['John', 'Doe']]);
        self::assertFileExists($file . '.partial');
        self::assertFileDoesNotExist($file);
        $writer->terminate(BatchStatus::Completed);

        self::assertFileDoesNotExist($file . '.partial');
        self::assertFileContents($file, <<<CSV
        firstName,lastName
        John,Doe
        CSV);
    }

    #[DataProvider('typesAndUnsuccessfulStatuses')]
    public function testKeepTemporaryFileWhenJobDoesNotComplete(string $type, BatchStatus $status): void
    {
        $file = self::WRITE_DIR . '/temporary-keep-' . $status->name . '.' . $type;

        $writer = self::writer($file, PartialOutput::Keep, '.partial');
        $writer->write([['John', 'Doe']]);
        $writer->terminate($status);

        self::assertFileDoesNotExist($file);
        self::assertFileExists($file . '.partial');
        // the temporary file is complete as well, under its temporary name
        \rename($file . '.partial', $file);
        self::assertFileContents($file, 'John,Doe');
    }

    #[DataProvider('typesAndUnsuccessfulStatuses')]
    public function testDeleteTemporaryFileWhenJobDoesNotComplete(string $type, BatchStatus $status): void
    {
        $file = self::WRITE_DIR . '/temporary-delete-' . $status->name . '.' . $type;

        $writer = self::writer($file, PartialOutput::Delete, '.partial');
        $writer->write([['John', 'Doe']]);
        $writer->terminate($status);

        self::assertFileDoesNotExist($file);
        self::assertFileDoesNotExist($file . '.partial');
    }

    public function testCannotRenameTemporaryFile(): void
    {
        $file = self::WRITE_DIR . '/temporary-cannot-rename.csv';
        \mkdir($file, 0777, true);

        $writer = self::writer($file, PartialOutput::Keep, '.partial');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Cannot rename %s.partial to %s.', $file, $file));
        $writer->terminate(BatchStatus::Completed);
    }

    public function testDeleteTemporaryFileWhenRenameFails(): void
    {
        $file = self::WRITE_DIR . '/temporary-cannot-rename-delete.csv';
        \mkdir($file, 0777, true);

        $writer = self::writer($file, PartialOutput::Delete, '.partial');

        try {
            $writer->terminate(BatchStatus::Completed);
            self::fail('The file should not have been renamed');
        } catch (RuntimeException $error) {
            self::assertSame(\sprintf('Cannot rename %s.partial to %s.', $file, $file), $error->getMessage());
        }

        self::assertFileDoesNotExist($file . '.partial');
    }

    #[DataProvider('partialOutputs')]
    public function testReleaseFileWhenInitializationFails(string $type, PartialOutput $onFailure): void
    {
        $file = self::WRITE_DIR . '/invalid-sheet-name-' . $onFailure->name . '.' . $type;
        $streams = \count(\get_resources('stream'));

        $writer = new FlatFileWriter(
            filePath: new StaticValueParameterAccessor($file),
            defaultSheet: 'invalid/name',
            onFailure: $onFailure,
        );
        $writer->setJobExecution(JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger()));

        try {
            $writer->initialize();
            self::fail('The writer should have failed');
        } catch (InvalidSheetNameException) {
        }

        self::assertCount($streams, \get_resources('stream'), 'Every file was closed');
        if ($onFailure === PartialOutput::Keep) {
            self::assertFileExists($file);
        } else {
            self::assertFileDoesNotExist($file);
        }
    }

    public static function partialOutputs(): \Generator
    {
        foreach (['ods', 'xlsx'] as $type) {
            yield [$type, PartialOutput::Keep];
            yield [$type, PartialOutput::Delete];
        }
    }

    public function testCannotDeleteFile(): void
    {
        $dir = self::WRITE_DIR . '/cannot-delete';
        $file = $dir . '/file.csv';

        $writer = self::writer($file, PartialOutput::Delete);
        \chmod($dir, 0555);

        try {
            $writer->terminate(BatchStatus::Failed);
            self::fail('The file should not have been deleted');
        } catch (RuntimeException $error) {
            self::assertSame(\sprintf('Cannot delete %s.', $file), $error->getMessage());
        } finally {
            \chmod($dir, 0777);
        }

        self::assertFileExists($file);
    }

    public function testDeletedFileIsNotAnError(): void
    {
        $file = self::WRITE_DIR . '/already-deleted.csv';

        $writer = self::writer($file, PartialOutput::Delete);
        \unlink($file);
        $writer->terminate(BatchStatus::Failed);

        self::assertFileDoesNotExist($file);
    }

    #[DataProvider('typesAndUnsuccessfulStatuses')]
    public function testTerminateWithoutInitializeWhenJobDoesNotComplete(string $type, BatchStatus $status): void
    {
        $file = self::WRITE_DIR . '/never-initialized.' . $type;
        $writer = new FlatFileWriter(new StaticValueParameterAccessor($file));
        $writer->terminate($status);

        self::assertFileDoesNotExist($file);
    }

    public static function typesAndUnsuccessfulStatuses(): \Generator
    {
        foreach (self::types() as [$type]) {
            yield [$type, BatchStatus::Failed];
            yield [$type, BatchStatus::Stopped];
        }
    }

    private static function writer(
        string $file,
        PartialOutput $onFailure = PartialOutput::Keep,
        string|null $temporarySuffix = null,
    ): FlatFileWriter {
        $writer = new FlatFileWriter(
            new StaticValueParameterAccessor($file),
            null,
            null,
            ['firstName', 'lastName'],
            $onFailure,
            $temporarySuffix,
        );
        $writer->setJobExecution(JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger()));
        $writer->initialize();

        return $writer;
    }

    private static function assertFileContents(string $filePath, string $inlineData): void
    {
        $type = \strtolower(\pathinfo($filePath, PATHINFO_EXTENSION));
        $strings = \array_merge(
            ...\array_map(
                fn(string $string) => \str_getcsv($string, ',', '"', '\\'),
                \explode(PHP_EOL, $inlineData),
            ),
        );

        switch ($type) {
            case 'csv':
                $fileContents = \file_get_contents($filePath);
                foreach ($strings as $string) {
                    self::assertStringContainsString($string, $fileContents);
                }
                break;

            case 'xlsx':
                $pathToSheetFile = $filePath . '#xl/worksheets/sheet1.xml';
                $xmlContents = \file_get_contents('zip://' . $pathToSheetFile);
                foreach ($strings as $string) {
                    self::assertStringContainsString("<t>$string</t>", $xmlContents);
                }
                break;

            case 'ods':
                $sheetContent = \file_get_contents('zip://' . $filePath . '#content.xml');
                if (!\preg_match('#<table:table[^>]+>[\s\S]*?<\/table:table>#', $sheetContent, $matches)) {
                    self::fail('No sheet found in file "' . $filePath . '".');
                }
                $sheetXmlAsString = $matches[0];
                foreach ($strings as $string) {
                    self::assertStringContainsString("<text:p>$string</text:p>", $sheetXmlAsString);
                }
                break;
        }
    }

    private static function assertSheetContents(string $filePath, string $sheet, string $inlineData): void
    {
        $type = \strtolower(\pathinfo($filePath, PATHINFO_EXTENSION));
        $strings = \array_merge(
            ...\array_map(
                fn(string $string) => \str_getcsv($string, ',', '"', '\\'),
                \explode(PHP_EOL, $inlineData),
            ),
        );

        switch ($type) {
            case 'csv':
                $fileContents = \file_get_contents($filePath);
                foreach ($strings as $string) {
                    self::assertStringContainsString($string, $fileContents);
                }
                break;

            case 'xlsx':
                $workbookContent = \file_get_contents('zip://' . $filePath . '#xl/workbook.xml');
                if (!\preg_match('#<sheet name="' . $sheet . '" sheetId="([0-9]+)"#', $workbookContent, $matches)) {
                    self::fail('Sheet ' . $sheet . ' was not found in file "' . $filePath . '".');
                }
                $sheetFilename = 'sheet' . $matches[1];
                $sheetContent = \file_get_contents('zip://' . $filePath . '#xl/worksheets/' . $sheetFilename . '.xml');
                foreach ($strings as $string) {
                    self::assertStringContainsString("<t>$string</t>", $sheetContent);
                }
                break;

            case 'ods':
                $sheetContent = \file_get_contents('zip://' . $filePath . '#content.xml');
                $regex = '#<table:table.+table:name="' . $sheet . '">[\s\S]*?<\/table:table>#';
                if (!\preg_match($regex, $sheetContent, $matches)) {
                    self::fail('Sheet ' . $sheet . ' was not found in file "' . $filePath . '".');
                }
                $sheetXmlAsString = $matches[0];
                foreach ($strings as $string) {
                    self::assertStringContainsString("<text:p>$string</text:p>", $sheetXmlAsString);
                }
                break;
        }
    }
}
