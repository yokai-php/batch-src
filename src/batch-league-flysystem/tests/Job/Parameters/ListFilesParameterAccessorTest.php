<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\League\Flysystem\Job\Parameters;

use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToListContents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Bridge\League\Flysystem\Job\Parameters\ListFilesParameterAccessor;
use Yokai\Batch\Exception\CannotAccessParameterException;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Tests\Bridge\League\Flysystem\Dummy\CannotListMemoryAdapter;

final class ListFilesParameterAccessorTest extends TestCase
{
    #[DataProvider('list')]
    public function testList(string $location, bool $deep, \Closure|null $filter, array $expected): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('root.csv', '');
        $filesystem->write('inbox/b.csv', '');
        $filesystem->write('inbox/a.CSV', '');
        $filesystem->write('inbox/c.txt', '');
        $filesystem->write('inbox/sub/d.csv', '');
        $filesystem->createDirectory('inbox/empty');

        $accessor = new ListFilesParameterAccessor(
            $filesystem,
            new StaticValueParameterAccessor($location),
            $deep,
            $filter,
        );

        self::assertSame(
            $expected,
            $accessor->get(JobExecution::createRoot('123456', 'phpunit', new NullJobExecutionLogger()))
        );
    }

    public static function list(): \Generator
    {
        yield 'Files of a directory' => [
            'inbox',
            false,
            null,
            ['inbox/a.CSV', 'inbox/b.csv', 'inbox/c.txt'],
        ];
        yield 'Files of a directory and its subdirectories' => [
            'inbox',
            true,
            null,
            ['inbox/a.CSV', 'inbox/b.csv', 'inbox/c.txt', 'inbox/sub/d.csv'],
        ];
        yield 'Files with an extension' => [
            'inbox',
            false,
            ListFilesParameterAccessor::withExtension('csv'),
            ['inbox/a.CSV', 'inbox/b.csv'],
        ];
        yield 'Files with a custom filter' => [
            'inbox',
            true,
            fn(FileAttributes $file) => \str_contains($file->path(), '/sub/'),
            ['inbox/sub/d.csv'],
        ];
        yield 'Files of an empty directory' => [
            'inbox/empty',
            false,
            null,
            [],
        ];
        yield 'Files of a directory that does not exist' => [
            'unknown',
            false,
            null,
            [],
        ];
    }

    public function testCannotList(): void
    {
        $this->expectException(CannotAccessParameterException::class);
        $this->expectExceptionMessage('Unable to list files in "inbox".');

        $accessor = new ListFilesParameterAccessor(
            new Filesystem(new CannotListMemoryAdapter(new UnableToListContents())),
            new StaticValueParameterAccessor('inbox'),
        );
        $accessor->get(JobExecution::createRoot('123456', 'phpunit', new NullJobExecutionLogger()));
    }

    public function testWrongLocationType(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Expecting argument to be string, but got null.');

        $accessor = new ListFilesParameterAccessor(
            new Filesystem(new InMemoryFilesystemAdapter()),
            new StaticValueParameterAccessor(null),
        );
        $accessor->get(JobExecution::createRoot('123456', 'phpunit', new NullJobExecutionLogger()));
    }
}
