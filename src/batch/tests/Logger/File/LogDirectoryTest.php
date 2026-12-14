<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Logger\File;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Yokai\Batch\Exception\CannotDeleteLogsException;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Logger\File\LogDirectory;

final class LogDirectoryTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = ARTIFACT_DIR . '/log-directory-' . \uniqid();
        \mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tmpDir);
    }

    #[DataProvider('references')]
    public function testReferenceFor(int $subDirectories, int $charsPerDirectory, string $id, string $expected): void
    {
        $directory = new LogDirectory($this->tmpDir, $subDirectories, $charsPerDirectory);

        self::assertSame($expected, $directory->referenceFor($id));
        self::assertTrue($directory->isReference($expected));
        self::assertSame($this->tmpDir . \DIRECTORY_SEPARATOR . $expected, $directory->pathOf($expected));
    }

    public static function references(): \Generator
    {
        // xxh128('60996f72-4f54-4184-9268-35ffdecf0de6') starts with "4469e7"
        $uuid = '60996f72-4f54-4184-9268-35ffdecf0de6';
        yield 'flat' => [0, 2, $uuid, "{$uuid}.log"];
        yield 'one level' => [1, 2, $uuid, "44/{$uuid}.log"];
        yield 'two levels' => [2, 2, $uuid, "44/69/{$uuid}.log"];
        yield 'three chars per level' => [2, 3, $uuid, "446/9e7/{$uuid}.log"];
        yield 'uniqid' => [0, 2, '6b06b4beac5f3', '6b06b4beac5f3.log'];
        yield 'ULID' => [0, 2, '01JEXNPZ8Y5A7J3TK0S3B5MZ8Q', '01JEXNPZ8Y5A7J3TK0S3B5MZ8Q.log'];
        yield 'encoded id' => [0, 2, 'import 2026/12/12', 'import%202026%2F12%2F12.log'];
        yield 'encoded parent directory' => [0, 2, '../../etc/passwd', '..%2F..%2Fetc%2Fpasswd.log'];
        yield 'encoded parent directory only' => [0, 2, '..', '...log'];
    }

    public function testLongestId(): void
    {
        $directory = new LogDirectory($this->tmpDir, 2);

        $reference = $directory->referenceFor(\str_repeat('a', 251));

        self::assertSame(255, \strlen(\basename($reference)));
    }

    #[DataProvider('tooLongIds')]
    public function testIdTooLongToNameAFile(string $id): void
    {
        $directory = new LogDirectory($this->tmpDir);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Job execution id "%s" is too long to name a log file.', $id));

        $directory->referenceFor($id);
    }

    public static function tooLongIds(): \Generator
    {
        yield 'too long' => [\str_repeat('a', 252)];
        yield 'too long once encoded' => [\str_repeat('é', 100)];
    }

    public function testSubDirectoriesSpreadIdsSharingTheSamePrefix(): void
    {
        $directory = new LogDirectory($this->tmpDir, 2);

        // uniqid() values generated a few seconds apart share their first characters
        self::assertNotSame(
            \dirname($directory->referenceFor('6b06b4beac5f3')),
            \dirname($directory->referenceFor('6b06b4c01d2e7')),
        );
    }

    #[DataProvider('invalidSubDirectories')]
    public function testInvalidSubDirectoriesConfiguration(
        int $subDirectories,
        int $charsPerDirectory,
        string $expectedMessage,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        new LogDirectory($this->tmpDir, $subDirectories, $charsPerDirectory);
    }

    public static function invalidSubDirectories(): \Generator
    {
        yield 'negative depth' => [-1, 2, '$subDirectories argument must be a positive integer or 0.'];
        yield 'no chars per directory' => [2, 0, '$charsPerDirectory argument must be a positive integer.'];
        yield 'negative chars per directory' => [2, -1, '$charsPerDirectory argument must be a positive integer.'];
        yield 'longer than the hash' => [5, 7, '$subDirectories * $charsPerDirectory must not exceed 32.'];
    }

    public function testNoCharsPerDirectoryWithoutSubDirectories(): void
    {
        $directory = new LogDirectory($this->tmpDir, 0, 0);

        self::assertSame('exec.log', $directory->referenceFor('exec'));
    }

    #[DataProvider('notReferences')]
    public function testNotReferences(string $reference): void
    {
        $reference = \str_replace('%tmp%', (string)\realpath($this->tmpDir), $reference);
        $directory = new LogDirectory($this->tmpDir . '/logs');

        self::assertFalse($directory->isReference($reference));

        try {
            $directory->pathOf($reference);
            self::fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(\sprintf('"%s" is not a reference to a log file.', $reference), $exception->getMessage());
        }
    }

    public static function notReferences(): \Generator
    {
        yield 'empty in-memory logs' => [''];
        yield 'in-memory logs' => ["[2026-11-25 10:00:00] INFO: Job started []\n"];
        yield 'in-memory logs ending like a reference' => ["[2026-11-25 10:00:00] INFO: Job started []\n../victim.log"];
        yield 'other extension' => ['victim.json'];
        yield 'new line' => ["exec\n1.log"];
        yield 'null byte' => ["victim.log\0.log"];
        yield 'parent directory' => ['../victim.log'];
        yield 'parent directory after a subdirectory' => ['ab/../../victim.log'];
        yield 'parent directory with backslashes' => ['ab\\..\\..\\victim.log'];
        yield 'absolute path' => ['%tmp%/victim.log'];
        yield 'UNC path' => ['\\\\server\\share\\victim.log'];
        yield 'absolute Windows path' => ['C:\\victim.log'];
        yield 'Windows drive relative path' => ['C:victim.log'];
    }

    public function testReadAndContent(): void
    {
        \mkdir($this->tmpDir . '/44/69', 0755, true);
        \file_put_contents($this->tmpDir . '/44/69/exec.log', "first line\nsecond line\r\nthird line\n");
        $directory = new LogDirectory($this->tmpDir, 2);

        self::assertSame(
            ['first line', 'second line', 'third line'],
            \iterator_to_array($directory->read('44/69/exec.log')),
        );
        self::assertSame("first line\nsecond line\r\nthird line\n", $directory->content('44/69/exec.log'));
    }

    public function testReadIsLazy(): void
    {
        \file_put_contents($this->tmpDir . '/exec.log', "first line\nsecond line\n");
        $directory = new LogDirectory($this->tmpDir);

        foreach ($directory->read('exec.log') as $line) {
            self::assertSame('first line', $line);
            break;
        }
    }

    public function testReadAndContentOfMissingFile(): void
    {
        $directory = new LogDirectory($this->tmpDir);

        self::assertSame([], \iterator_to_array($directory->read('missing.log')));
        self::assertSame('', $directory->content('missing.log'));
    }

    public function testDelete(): void
    {
        \mkdir($this->tmpDir . '/44/69', 0755, true);
        \file_put_contents($this->tmpDir . '/44/69/deleted.log', 'to be deleted');
        \file_put_contents($this->tmpDir . '/44/69/kept.log', 'to be kept');
        $directory = new LogDirectory($this->tmpDir, 2);

        $directory->delete('44/69/deleted.log');

        self::assertFileDoesNotExist($this->tmpDir . '/44/69/deleted.log');
        self::assertFileExists($this->tmpDir . '/44/69/kept.log');
    }

    public function testDeleteKeepsSubdirectories(): void
    {
        \mkdir($this->tmpDir . '/44/69', 0755, true);
        \file_put_contents($this->tmpDir . '/44/69/deleted.log', 'to be deleted');
        $directory = new LogDirectory($this->tmpDir, 2);

        $directory->delete('44/69/deleted.log');

        self::assertDirectoryExists($this->tmpDir . '/44/69');
    }

    public function testDeleteMissingFile(): void
    {
        $directory = new LogDirectory($this->tmpDir);

        $directory->delete('missing.log');
        $directory->delete('ab/cd/missing.log');

        self::assertSame([], \glob($this->tmpDir . '/*'));
    }

    public function testDeleteFileThatCannotBeDeleted(): void
    {
        // a directory cannot be deleted with unlink, whatever the user running the tests
        \mkdir($this->tmpDir . '/not-a-file.log');
        $directory = new LogDirectory($this->tmpDir);

        try {
            $directory->delete('not-a-file.log');
            self::fail('An exception should have been thrown.');
        } catch (CannotDeleteLogsException $exception) {
            self::assertSame('Cannot delete logs "not-a-file.log".', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
            self::assertStringContainsString('/not-a-file.log', $exception->getPrevious()->getMessage());
        }

        self::assertDirectoryExists($this->tmpDir . '/not-a-file.log');
    }

    #[DataProvider('notReferences')]
    public function testNeverReadsNorDeletesFilesOutsideTheDirectory(string $reference): void
    {
        $reference = \str_replace('%tmp%', (string)\realpath($this->tmpDir), $reference);
        // the subdirectories exist, so that a path going through them would designate "victim.log"
        \mkdir($this->tmpDir . '/logs/ab', 0755, true);
        \file_put_contents($this->tmpDir . '/victim.log', 'not a log file of the directory');
        $directory = new LogDirectory($this->tmpDir . '/logs');

        foreach ([
            fn() => \iterator_to_array($directory->read($reference)),
            fn() => $directory->content($reference),
            fn() => $directory->delete($reference),
        ] as $read) {
            try {
                $read();
                self::fail('An exception should have been thrown.');
            } catch (InvalidArgumentException) {
            }
        }

        self::assertSame('not a log file of the directory', \file_get_contents($this->tmpDir . '/victim.log'));
    }
}
