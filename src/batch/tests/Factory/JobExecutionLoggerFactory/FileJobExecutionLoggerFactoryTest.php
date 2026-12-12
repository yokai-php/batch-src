<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Factory\JobExecutionLoggerFactory;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Yokai\Batch\Exception\CannotDeleteLogsException;
use Yokai\Batch\Exception\FilesystemException;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\FileJobExecutionLoggerFactory;
use Yokai\Batch\Logger\File\FileJobExecutionLogger;
use Yokai\Batch\Logger\File\LogDirectory;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Test\Clock\FrozenClock;

final class FileJobExecutionLoggerFactoryTest extends TestCase
{
    private string $tmpDir;

    private FrozenClock $clock;

    protected function setUp(): void
    {
        $this->tmpDir = ARTIFACT_DIR . '/file-job-execution-logger-factory-' . \uniqid();
        \mkdir($this->tmpDir, 0755, true);
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-12 13:14:15'));
    }

    protected function tearDown(): void
    {
        if (\is_dir($this->tmpDir . '/read-only')) {
            \chmod($this->tmpDir . '/read-only', 0755);
        }
        (new Filesystem())->remove($this->tmpDir);
    }

    public function testCreate(): void
    {
        $factory = $this->factory($this->tmpDir . '/logs', 2);

        $logger = $factory->create('60996f72-4f54-4184-9268-35ffdecf0de6');

        self::assertInstanceOf(FileJobExecutionLogger::class, $logger);
        self::assertSame('44/69/60996f72-4f54-4184-9268-35ffdecf0de6.log', $logger->getReference());
        // the directory is created with the logger, the file with the first line
        self::assertDirectoryExists($this->tmpDir . '/logs/44/69');
        self::assertFileDoesNotExist($this->tmpDir . '/logs/44/69/60996f72-4f54-4184-9268-35ffdecf0de6.log');

        $logger->info('Job started');

        self::assertSame(
            '[2026-12-12 13:14:15] INFO: Job started []' . \PHP_EOL,
            \file_get_contents($this->tmpDir . '/logs/44/69/60996f72-4f54-4184-9268-35ffdecf0de6.log'),
        );
    }

    public function testCreateInAnExistingDirectory(): void
    {
        $factory = $this->factory($this->tmpDir);

        $factory->create('first')->info('First');
        $factory->create('second')->info('Second');

        self::assertFileExists($this->tmpDir . '/first.log');
        self::assertFileExists($this->tmpDir . '/second.log');
    }

    #[DataProvider('unsafeJobExecutionIds')]
    public function testCreateEncodesIdsThatWouldDesignateAnotherFile(string $id, string $expectedFile): void
    {
        $factory = $this->factory($this->tmpDir . '/logs');

        $logger = $factory->create($id);
        $logger->info('Job started');

        self::assertSame($expectedFile, $logger->getReference());
        self::assertFileExists($this->tmpDir . '/logs/' . $expectedFile);
        self::assertSame(['logs'], \array_map('basename', (array)\glob($this->tmpDir . '/*')));
    }

    public static function unsafeJobExecutionIds(): \Generator
    {
        yield 'parent directory' => ['../escape', '..%2Fescape.log'];
        yield 'absolute path' => ['/absolute', '%2Fabsolute.log'];
        yield 'parent directory with backslashes' => ['x\\..\\..\\escape', 'x%5C..%5C..%5Cescape.log'];
        yield 'new line' => ["exec\n1", 'exec%0A1.log'];
    }

    public function testCreateFailsWhenTheIdIsTooLongToNameAFile(): void
    {
        $factory = $this->factory($this->tmpDir . '/logs');

        try {
            $factory->create(\str_repeat('a', 252));
            self::fail('An exception should have been thrown.');
        } catch (InvalidArgumentException) {
        }

        self::assertDirectoryDoesNotExist($this->tmpDir . '/logs');
    }

    public function testRestoreOnAServerWhereTheDirectoryDoesNotExist(): void
    {
        // created on the web server, executed by a worker which does not share the directory
        $web = $this->factory($this->tmpDir . '/web', 2);
        $worker = $this->factory($this->tmpDir . '/worker', 2);

        $logger = $worker->restore($web->create('exec')->getReference());
        $logger->info('Job started');

        self::assertSame(['[2026-12-12 13:14:15] INFO: Job started []'], \iterator_to_array($logger->getLogs()));
    }

    public function testCreateFailsWhenTheDirectoryCannotBeCreated(): void
    {
        // a file stands where the directory should be
        \file_put_contents($this->tmpDir . '/logs', 'not a directory');
        $factory = $this->factory($this->tmpDir . '/logs');

        $this->expectException(FilesystemException::class);
        $this->expectExceptionMessage(\sprintf('Cannot create dir "%s/logs".', $this->tmpDir));

        $factory->create('exec');
    }

    public function testCreateFailsWhenTheDirectoryCannotBeWritten(): void
    {
        if (\function_exists('posix_getuid') && \posix_getuid() === 0) {
            self::markTestSkipped('The root user can write in any directory.');
        }

        \mkdir($this->tmpDir . '/read-only', 0555);
        $factory = $this->factory($this->tmpDir . '/read-only');

        $this->expectException(FilesystemException::class);
        $this->expectExceptionMessage(\sprintf('Cannot write to dir "%s/read-only".', $this->tmpDir));

        $factory->create('exec');
    }

    public function testRestore(): void
    {
        \file_put_contents($this->tmpDir . '/exec.log', '[2026-12-12 13:00:00] INFO: Job started []' . \PHP_EOL);
        $factory = $this->factory($this->tmpDir);

        $logger = $factory->restore('exec.log');
        $logger->info('Job restarted');

        self::assertInstanceOf(FileJobExecutionLogger::class, $logger);
        self::assertSame('exec.log', $logger->getReference());
        self::assertSame(
            ['[2026-12-12 13:00:00] INFO: Job started []', '[2026-12-12 13:14:15] INFO: Job restarted []'],
            \iterator_to_array($logger->getLogs()),
        );
    }

    #[DataProvider('inMemoryLogs')]
    public function testRestoreInMemoryLogs(string $logs): void
    {
        // A job execution which logs were stored by the in-memory logger before switching to this factory,
        // or nothing at all, for instance a pending execution waiting in a message queue.
        $factory = $this->factory($this->tmpDir);

        $logger = $factory->restore($logs);

        self::assertInstanceOf(InMemoryJobExecutionLogger::class, $logger);
        self::assertSame($logs, $logger->getLogsContent());

        // still writable
        $logger->info('Job restarted');
        self::assertSame($logs . '[2026-12-12 13:14:15] INFO: Job restarted []' . \PHP_EOL, $logger->getReference());
        self::assertSame([], \glob($this->tmpDir . '/*'));
    }

    public static function inMemoryLogs(): \Generator
    {
        yield 'no logs' => [''];
        yield 'logs' => ['[2026-12-12 13:00:00] INFO: Job started []' . \PHP_EOL];
        yield 'logs ending like a reference' => ["[2026-12-12 13:00:00] INFO: Job started []\n../victim.log"];
    }

    public function testDelete(): void
    {
        $factory = $this->factory($this->tmpDir, 2);
        $deleted = $factory->create('deleted');
        $deleted->info('To be deleted');
        $kept = $factory->create('kept');
        $kept->info('To be kept');

        $factory->delete($deleted->getReference());
        $factory->delete($deleted->getReference());

        self::assertSame([], \iterator_to_array($deleted->getLogs()));
        self::assertNotSame([], \iterator_to_array($kept->getLogs()));
    }

    public function testDeleteInMemoryLogs(): void
    {
        \file_put_contents($this->tmpDir . '/victim.log', 'not a log file of the factory');
        $factory = $this->factory($this->tmpDir . '/logs');

        $factory->delete('');
        $factory->delete("[2026-12-12 13:00:00] INFO: Job started []\n../victim.log");
        $factory->delete('../victim.log');

        self::assertFileExists($this->tmpDir . '/victim.log');
    }

    public function testDeleteFileThatCannotBeDeleted(): void
    {
        // a directory cannot be deleted with unlink, whatever the user running the tests
        \mkdir($this->tmpDir . '/not-a-file.log');
        $factory = $this->factory($this->tmpDir);

        $this->expectException(CannotDeleteLogsException::class);

        $factory->delete('not-a-file.log');
    }

    private function factory(string $directory, int $subDirectories = 0): FileJobExecutionLoggerFactory
    {
        return new FileJobExecutionLoggerFactory(new LogDirectory($directory, $subDirectories), $this->clock);
    }
}
