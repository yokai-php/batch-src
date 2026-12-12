<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\League\Flysystem\Job;

use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Bridge\League\Flysystem\Job\DeleteFilesJob;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Tests\Bridge\League\Flysystem\Dummy\CannotDeleteMemoryAdapter;

final class DeleteFilesJobTest extends TestCase
{
    public function testWithOneFile(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('file.txt', 'TO BE DELETED');
        $filesystem->write('other.txt', 'NOT TO BE DELETED');

        $job = new DeleteFilesJob(new StaticValueParameterAccessor('file.txt'), $filesystem);
        $job->execute(
            $execution = JobExecution::createRoot('123456', 'phpunit-delete-file', new InMemoryJobExecutionLogger(
                new SystemClock()
            ))
        );

        self::assertFalse($filesystem->has('file.txt'), 'file.txt does not exists anymore');
        self::assertTrue($filesystem->has('other.txt'), 'other.txt still exists');
        self::assertCount(0, $execution->getFailures());
        self::assertStringContainsString('Deleted file from filesystem.', $execution->getLogger()->getLogsContent());
    }

    public function testWithMultipleFiles(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('file-1.txt', 'FILE 1');
        $filesystem->write('file-2.txt', 'FILE 2');

        $job = new DeleteFilesJob(new StaticValueParameterAccessor(['file-1.txt', 'file-2.txt']), $filesystem);
        $job->execute(
            $execution = JobExecution::createRoot('123456', 'phpunit-delete-file', new InMemoryJobExecutionLogger(
                new SystemClock()
            ))
        );

        self::assertFalse($filesystem->has('file-1.txt'), 'file-1.txt does not exists anymore');
        self::assertFalse($filesystem->has('file-2.txt'), 'file-2.txt does not exists anymore');
        self::assertCount(0, $execution->getFailures());
    }

    public function testCannotDelete(): void
    {
        $filesystem = new Filesystem(new CannotDeleteMemoryAdapter(UnableToDeleteFile::atLocation('file.txt')));
        $filesystem->write('file.txt', 'CANNOT BE DELETED');

        $job = new DeleteFilesJob(new StaticValueParameterAccessor('file.txt'), $filesystem);
        $job->execute(
            $execution = JobExecution::createRoot('123456', 'phpunit-delete-file', new InMemoryJobExecutionLogger(
                new SystemClock()
            ))
        );

        self::assertTrue($filesystem->has('file.txt'), 'file.txt still exists');
        self::assertCount(1, $execution->getFailures());
        // The message of the failure is logged, then the line of the job, with the file
        $logs = $execution->getLogger()->getLogsContent();
        self::assertStringContainsString('ERROR: Unable to delete file located at: file.txt. []', $logs);
        self::assertStringContainsString('ERROR: Unable to delete file from filesystem. {"file":"file.txt"}', $logs);
    }

    public function testFilesystemExceptionOnDelete(): void
    {
        $filesystem = new Filesystem(new CannotDeleteMemoryAdapter(new CorruptedPathDetected()));
        $filesystem->write('file.txt', 'CANNOT BE DELETED');

        $job = new DeleteFilesJob(new StaticValueParameterAccessor('file.txt'), $filesystem);
        $job->execute(
            $execution = JobExecution::createRoot('123456', 'phpunit-delete-file', new InMemoryJobExecutionLogger(
                new SystemClock()
            ))
        );

        self::assertTrue($filesystem->has('file.txt'), 'file.txt still exists');
        self::assertCount(1, $execution->getFailures());
        self::assertStringContainsString('Unable to delete file.', $execution->getLogger()->getLogsContent());
    }

    public function testWrongLocationType(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Expecting argument to be string|string[], but got null.');

        $job = new DeleteFilesJob(
            new StaticValueParameterAccessor(null),
            new Filesystem(new InMemoryFilesystemAdapter()),
        );
        $job->execute(
            JobExecution::createRoot('123456', 'phpunit-delete-file', new InMemoryJobExecutionLogger(new SystemClock()))
        );
    }

    public function testWrongLocationTypeInList(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Expecting argument to be string, but got int.');

        $job = new DeleteFilesJob(
            new StaticValueParameterAccessor([123]),
            new Filesystem(new InMemoryFilesystemAdapter()),
        );
        $job->execute(
            JobExecution::createRoot('123456', 'phpunit-delete-file', new InMemoryJobExecutionLogger(new SystemClock()))
        );
    }
}
