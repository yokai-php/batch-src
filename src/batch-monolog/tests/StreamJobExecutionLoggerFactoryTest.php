<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Monolog;

use DateTimeImmutable;
use Monolog\Formatter\JsonFormatter;
use Monolog\Processor\PsrLogMessageProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLogger;
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\CannotDeleteLogsException;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Test\Clock\FrozenClock;

final class StreamJobExecutionLoggerFactoryTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = ARTIFACT_DIR . '/stream-job-execution-logger-factory-' . \uniqid();
        \mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tmpDir);
    }

    public function testCreateReturnsStreamJobExecutionLogger(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());

        self::assertInstanceOf(StreamJobExecutionLogger::class, $factory->create('exec-1'));
    }

    public function testCreateUsesJobExecutionIdAsRelativeReference(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());

        $logger = $factory->create('exec-abc');

        self::assertSame('exec-abc.log', $logger->getReference());
    }

    public function testCreateGeneratesDistinctReferencePerExecutionId(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());

        $first = $factory->create('exec-1');
        $second = $factory->create('exec-2');

        self::assertNotSame($first->getReference(), $second->getReference());
    }

    public function testCreatedLoggerIsInitiallyEmpty(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());

        $logger = $factory->create('exec-empty');

        self::assertSame([], \iterator_to_array($logger->getLogs()));
        self::assertSame('', $logger->getLogsContent());
    }

    public function testRestoreReturnsLoggerWithGivenReference(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());

        $logger = $factory->restore('existing.log');

        self::assertSame('existing.log', $logger->getReference());
    }

    public function testRestoreReadsExistingFileContent(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());

        \file_put_contents($this->tmpDir . '/existing.log', "line one\nline two\n");

        $logger = $factory->restore('existing.log');

        self::assertStringContainsString('line one', $logger->getLogsContent());
        self::assertStringContainsString('line two', $logger->getLogsContent());
    }

    public function testClockIsPassedToLoggers(): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new FrozenClock(new DateTimeImmutable('2026-12-12 13:14:15')),
        );

        $logger = $factory->create('exec-clock');
        $logger->info('stream log');
        self::assertStringStartsWith('[2026-12-12T13:14:15', $logger->getLogsContent());

        $logger = $factory->restore('');
        $logger->info('in memory log');
        self::assertStringStartsWith('[2026-12-12 13:14:15]', $logger->getLogsContent());
    }

    public function testProcessorIsPassedToLogger(): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new SystemClock(),
            [new PsrLogMessageProcessor()],
        );

        $logger = $factory->create('exec-proc');
        $logger->info('value is {val}', ['val' => 'hello']);

        self::assertStringContainsString('value is hello', $logger->getLogsContent());
    }

    public function testFormatterIsPassedToLogger(): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new SystemClock(),
            [],
            new JsonFormatter(),
        );

        $logger = $factory->create('exec-fmt');
        $logger->info('json log');

        $decoded = \json_decode($logger->getLogsContent(), true);

        self::assertIsArray($decoded);
        self::assertSame('json log', $decoded['message']);
    }

    public function testCreateWithSubDirectoriesBuildsNestedReference(): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new SystemClock(),
            subDirectories: 2,
            charsPerDirectory: 2,
        );

        $logger = $factory->create('60996f72-4f54-4184-9268-35ffdecf0de6');

        // xxh128('60996f72-4f54-4184-9268-35ffdecf0de6') starts with "4469"
        self::assertSame('44/69/60996f72-4f54-4184-9268-35ffdecf0de6.log', $logger->getReference());
    }

    public function testCreateWithSubDirectoriesWritesFileInSubdirectory(): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new SystemClock(),
            subDirectories: 2,
            charsPerDirectory: 2,
        );

        $logger = $factory->create('60996f72-4f54-4184-9268-35ffdecf0de6');
        $logger->info('nested log');

        self::assertFileExists($this->tmpDir . '/44/69/60996f72-4f54-4184-9268-35ffdecf0de6.log');
        self::assertStringContainsString('nested log', $logger->getLogsContent());
    }

    public function testRestoreWithSubDirectoryReferenceReadsFileContent(): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new SystemClock(),
            subDirectories: 2,
            charsPerDirectory: 2,
        );

        \mkdir($this->tmpDir . '/60/99', 0755, true);
        \file_put_contents($this->tmpDir . '/60/99/exec.log', "restored line\n");

        $logger = $factory->restore('60/99/exec.log');

        self::assertSame('60/99/exec.log', $logger->getReference());
        self::assertStringContainsString('restored line', $logger->getLogsContent());
    }

    public function testSubDirectoriesSpreadIdsSharingTheSamePrefix(): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new SystemClock(),
            subDirectories: 2,
            charsPerDirectory: 2,
        );

        // uniqid() values generated a few seconds apart share their first characters
        $first = $factory->create('6b06b4beac5f3')->getReference();
        $second = $factory->create('6b06b4c01d2e7')->getReference();

        self::assertNotSame(\dirname($first), \dirname($second));
    }

    public function testCharsPerDirectoryDefaultsToTwo(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock(), subDirectories: 3);

        self::assertSame(
            '44/69/e7/60996f72-4f54-4184-9268-35ffdecf0de6.log',
            $factory->create('60996f72-4f54-4184-9268-35ffdecf0de6')->getReference(),
        );
    }

    #[DataProvider('invalidSubDirectories')]
    public function testInvalidSubDirectoriesConfiguration(int $subDirectories, int $charsPerDirectory): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new SystemClock(),
            subDirectories: $subDirectories,
            charsPerDirectory: $charsPerDirectory,
        );
    }

    public static function invalidSubDirectories(): \Generator
    {
        yield 'negative depth' => [-1, 2];
        yield 'no chars per directory' => [2, 0];
        yield 'negative chars per directory' => [2, -1];
        yield 'longer than the hash' => [5, 7];
    }

    public function testRestoreEmptyReferenceFallsBackToInMemoryLogger(): void
    {
        // A job execution stored by the in-memory logger before anything was logged,
        // for instance a pending execution waiting in a message queue when switching to this factory.
        $logger = (new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock()))->restore('');

        self::assertInstanceOf(InMemoryJobExecutionLogger::class, $logger);

        $logger->info('Job started');

        self::assertStringContainsString('Job started', $logger->getLogsContent());
    }

    public function testRestoreInMemoryLogsReferenceFallsBackToInMemoryLogger(): void
    {
        // A job execution which logs were stored by the in-memory logger before switching to this factory.
        $logs = "[2026-11-25T10:00:00+00:00] INFO: Job started []\n[2026-11-25T10:00:01+00:00] INFO: Job ended []\n";

        $logger = (new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock()))->restore($logs);

        self::assertInstanceOf(InMemoryJobExecutionLogger::class, $logger);
        self::assertSame($logs, $logger->getLogsContent());
        self::assertSame([], \glob($this->tmpDir . '/*'));
    }

    #[DataProvider('invalidJobExecutionIds')]
    public function testCreateRefusesIdsThatWouldDesignateAnotherFile(string $id, int $subDirectories): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir . '/logs',
            new SystemClock(),
            subDirectories: $subDirectories,
        );

        try {
            $factory->create($id);
            self::fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString($id, $exception->getMessage());
        }

        self::assertSame([], \glob($this->tmpDir . '/*'));
    }

    public static function invalidJobExecutionIds(): \Generator
    {
        yield 'parent directory' => ['../escape', 0];
        yield 'parent directory in subdirectories' => ['../../../escape', 2];
        yield 'absolute path' => ['/absolute', 0];
        yield 'Windows drive' => ['a:b', 0];
        yield 'parent directory with backslashes' => ['x\\..\\..\\escape', 0];
        yield 'new line' => ["exec\n1", 0];
        yield 'null byte' => ["exec\0", 0];
    }

    public function testDeleteRemovesLogFile(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());
        $logger = $factory->create('exec-delete');
        $logger->info('to be deleted');
        $kept = $factory->create('exec-kept');
        $kept->info('to be kept');
        self::assertFileExists($this->tmpDir . '/exec-delete.log');

        $factory->delete($logger->getReference());

        self::assertFileDoesNotExist($this->tmpDir . '/exec-delete.log');
        self::assertFileExists($this->tmpDir . '/exec-kept.log');
    }

    public function testDeleteRemovesLogFileInSubdirectoriesAndKeepsSubdirectories(): void
    {
        $factory = new StreamJobExecutionLoggerFactory(
            $this->tmpDir,
            new SystemClock(),
            subDirectories: 2,
            charsPerDirectory: 2,
        );
        $logger = $factory->create('60996f72-4f54-4184-9268-35ffdecf0de6');
        $logger->info('to be deleted');
        self::assertFileExists($this->tmpDir . '/44/69/60996f72-4f54-4184-9268-35ffdecf0de6.log');

        $factory->delete($logger->getReference());

        self::assertFileDoesNotExist($this->tmpDir . '/44/69/60996f72-4f54-4184-9268-35ffdecf0de6.log');
        self::assertDirectoryExists($this->tmpDir . '/44/69');
    }

    public function testDeleteMissingLogFile(): void
    {
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());
        // nothing was logged: the file was never created
        $logger = $factory->create('exec-nothing-logged');

        $factory->delete($logger->getReference());
        $factory->delete('ab/cd/already-deleted.log');

        self::assertSame([], \glob($this->tmpDir . '/*'));
    }

    public function testDeleteLogFileThatCannotBeDeleted(): void
    {
        // a directory cannot be deleted with unlink, whatever the user running the tests
        \mkdir($this->tmpDir . '/not-a-file.log');
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir, new SystemClock());

        try {
            $factory->delete('not-a-file.log');
            self::fail('An exception should have been thrown.');
        } catch (CannotDeleteLogsException $exception) {
            self::assertSame('Cannot delete logs "not-a-file.log".', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
            self::assertStringContainsString('/not-a-file.log', $exception->getPrevious()->getMessage());
        }

        self::assertDirectoryExists($this->tmpDir . '/not-a-file.log');
    }

    #[DataProvider('referencesOutsideTheDirectory')]
    public function testDeleteIgnoresReferencesOutsideTheDirectory(string $reference): void
    {
        $reference = \str_replace('%tmp%', (string)\realpath($this->tmpDir), $reference);
        // files of the factory are in a subdirectory: "victim.log" is next to it
        // the subdirectories exist, so that a path going through them would designate "victim.log"
        \mkdir($this->tmpDir . '/logs/ab', 0755, true);
        \file_put_contents($this->tmpDir . '/victim.log', 'not a log file of the factory');
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir . '/logs', new SystemClock());

        $factory->delete($reference);

        self::assertFileExists($this->tmpDir . '/victim.log');
    }

    #[DataProvider('referencesOutsideTheDirectory')]
    public function testRestoreReadsReferencesOutsideTheDirectoryAsInMemoryLogs(string $reference): void
    {
        $reference = \str_replace('%tmp%', (string)\realpath($this->tmpDir), $reference);
        \file_put_contents($this->tmpDir . '/victim.log', 'not a log file of the factory');
        $factory = new StreamJobExecutionLoggerFactory($this->tmpDir . '/logs', new SystemClock());

        $logger = $factory->restore($reference);

        self::assertInstanceOf(InMemoryJobExecutionLogger::class, $logger);
        self::assertSame($reference, $logger->getLogsContent());
    }

    public static function referencesOutsideTheDirectory(): \Generator
    {
        yield 'parent directory' => ['../victim.log'];
        yield 'parent directory after a subdirectory' => ['ab/../../victim.log'];
        yield 'parent directory with backslashes' => ['ab\\..\\..\\victim.log'];
        yield 'absolute path' => ['%tmp%/victim.log'];
        yield 'absolute Windows path' => ['C:\\victim.log'];
        yield 'null byte' => ["victim.log\0.log"];
        yield 'in-memory logs' => ["[2026-11-25T10:00:00+00:00] INFO: Job started []\n../victim.log"];
    }
}
