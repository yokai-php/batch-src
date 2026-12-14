<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Logger\File;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Filesystem\Filesystem;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Logger\File\FileJobExecutionLogger;
use Yokai\Batch\Logger\File\LogDirectory;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Test\Clock\FrozenClock;

final class FileJobExecutionLoggerTest extends TestCase
{
    private string $tmpDir;

    private FrozenClock $clock;

    protected function setUp(): void
    {
        $this->tmpDir = ARTIFACT_DIR . '/file-job-execution-logger-' . \uniqid();
        \mkdir($this->tmpDir, 0755, true);
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-12 13:14:15'));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tmpDir);
    }

    public function testLogLevels(): void
    {
        $logger = $this->logger('exec.log');

        $logger->emergency('Emergency');
        $logger->alert('Alert');
        $logger->critical('Critical');
        $logger->error('Error');
        $logger->warning('Warning');
        $logger->notice('Notice');
        $logger->info('Info');
        $logger->debug('Debug', ['foo' => 'bar']);
        $logger->log('unknown', 'Unknown');

        $expected = [
            '[2026-12-12 13:14:15] EMERGENCY: Emergency []',
            '[2026-12-12 13:14:15] ALERT: Alert []',
            '[2026-12-12 13:14:15] CRITICAL: Critical []',
            '[2026-12-12 13:14:15] ERROR: Error []',
            '[2026-12-12 13:14:15] WARNING: Warning []',
            '[2026-12-12 13:14:15] NOTICE: Notice []',
            '[2026-12-12 13:14:15] INFO: Info []',
            '[2026-12-12 13:14:15] DEBUG: Debug {"foo":"bar"}',
            '[2026-12-12 13:14:15] : Unknown []',
        ];
        self::assertSame($expected, \iterator_to_array($logger->getLogs()));
        self::assertSame(\implode(\PHP_EOL, $expected) . \PHP_EOL, $logger->getLogsContent());
        self::assertSame($logger->getLogsContent(), \file_get_contents($this->tmpDir . '/exec.log'));
    }

    public function testSameLinesAsTheInMemoryLogger(): void
    {
        $file = $this->logger('exec.log');
        $memory = new InMemoryJobExecutionLogger($this->clock);

        foreach ([$file, $memory] as $logger) {
            $logger->info('Item imported', ['id' => 42]);
            $logger->log(LogLevel::ERROR, "Item failed\nwith a message on two lines", ['name' => "Fran\xE7ois"]);
        }

        self::assertSame($memory->getLogsContent(), $file->getLogsContent());
        self::assertCount(2, \iterator_to_array($file->getLogs()));
    }

    public function testReferenceIsStable(): void
    {
        $logger = $this->logger('ab/exec.log');
        self::assertSame('ab/exec.log', $logger->getReference());

        \mkdir($this->tmpDir . '/ab');
        $logger->info('Logged');
        self::assertSame('ab/exec.log', $logger->getReference());
    }

    public function testFileIsCreatedWithTheFirstLine(): void
    {
        $logger = $this->logger('exec.log');

        self::assertFileDoesNotExist($this->tmpDir . '/exec.log');
        self::assertSame([], \iterator_to_array($logger->getLogs()));
        self::assertSame('', $logger->getLogsContent());

        $logger->info('First line');

        self::assertFileExists($this->tmpDir . '/exec.log');
    }

    public function testLinesAreAppendedToAnExistingFile(): void
    {
        // a job execution restored to be run again keeps its previous logs
        \file_put_contents($this->tmpDir . '/exec.log', '[2026-12-12 13:00:00] INFO: Previous run []' . \PHP_EOL);
        $logger = $this->logger('exec.log');

        $logger->info('Next run');

        self::assertSame(
            ['[2026-12-12 13:00:00] INFO: Previous run []', '[2026-12-12 13:14:15] INFO: Next run []'],
            \iterator_to_array($logger->getLogs()),
        );
    }

    public function testLinesAreWrittenImmediately(): void
    {
        $logger = $this->logger('exec.log');

        $logger->info('First line');

        // read by another process, while the logger is still open
        self::assertSame(
            '[2026-12-12 13:14:15] INFO: First line []' . \PHP_EOL,
            \file_get_contents($this->tmpDir . '/exec.log')
        );
    }

    public function testFileIsClosedWhenTheLoggerIsDestroyed(): void
    {
        $logger = $this->logger('exec.log');
        $logger->info('Logged');
        $handles = \count(\get_resources('stream'));

        unset($logger);

        self::assertSame($handles - 1, \count(\get_resources('stream')));
    }

    public function testLinesOfTwoLoggersAreAppendedToTheSameFile(): void
    {
        $first = $this->logger('exec.log');
        $second = $this->logger('exec.log');

        for ($i = 0; $i < 100; $i++) {
            $first->info('First logger ' . \str_repeat('a', 1000), ['line' => $i]);
            $second->info('Second logger ' . \str_repeat('b', 1000), ['line' => $i]);
        }

        $lines = \iterator_to_array($first->getLogs());
        self::assertCount(200, $lines);
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression(
                '/^\[[^]]+] INFO: (First logger a{1000}|Second logger b{1000}) \{"line":\d+}$/',
                $line
            );
        }
    }

    public function testWritingAfterTheFileWasDeleted(): void
    {
        $logger = $this->logger('exec.log');
        $logger->info('Before');
        \unlink($this->tmpDir . '/exec.log');

        // the file is still open: lines are lost, but logging does not fail
        $logger->info('After');

        self::assertSame([], \iterator_to_array($logger->getLogs()));
    }

    public function testWritingBeforeTheFileWasCreatedAfterItWasDeleted(): void
    {
        $logger = $this->logger('exec.log');
        \file_put_contents($this->tmpDir . '/exec.log', 'Previous run' . \PHP_EOL);
        \unlink($this->tmpDir . '/exec.log');

        $logger->info('Logged');

        self::assertSame(['[2026-12-12 13:14:15] INFO: Logged []'], \iterator_to_array($logger->getLogs()));
    }

    public function testMissingDirectoryIsCreated(): void
    {
        // the logger was created on another server, or its directory was removed since
        $logger = $this->logger('ab/cd/exec.log');

        $logger->info('Logged');

        self::assertSame(['[2026-12-12 13:14:15] INFO: Logged []'], \iterator_to_array($logger->getLogs()));
    }

    public function testFileThatCannotBeOpenedWarnsOnceAndNeverThrows(): void
    {
        // a file stands where the directory should be: the directory cannot be created, the file cannot be opened
        \file_put_contents($this->tmpDir . '/missing', 'not a directory');
        $logger = $this->logger('missing/exec.log');

        $warnings = $this->collectWarnings(function () use ($logger): void {
            $logger->info('First');
            $logger->info('Second');
        });

        self::assertSame(
            [\sprintf('Cannot open job execution log file "%s/missing/exec.log".', $this->tmpDir)],
            $warnings,
        );
        self::assertSame([], \iterator_to_array($logger->getLogs()));
    }

    public function testFileOpenedLaterAfterAFailure(): void
    {
        \file_put_contents($this->tmpDir . '/later', 'not a directory');
        $logger = $this->logger('later/exec.log');

        $this->collectWarnings(fn() => $logger->info('Lost'));
        \unlink($this->tmpDir . '/later');
        $warnings = $this->collectWarnings(fn() => $logger->info('Written'));

        self::assertSame([], $warnings);
        self::assertSame(['[2026-12-12 13:14:15] INFO: Written []'], \iterator_to_array($logger->getLogs()));
    }

    public function testLineThatCannotBeWrittenWarnsOnceAndNeverThrows(): void
    {
        if (!\file_exists('/dev/full')) {
            self::markTestSkipped('Needs /dev/full to simulate a full disk.');
        }

        // a full disk: every write fails
        \symlink('/dev/full', $this->tmpDir . '/exec.log');
        $logger = $this->logger('exec.log');

        $warnings = $this->collectWarnings(function () use ($logger): void {
            $logger->info('First');
            $logger->info('Second');
        });

        self::assertSame(
            [\sprintf('Cannot write to job execution log file "%s/exec.log".', $this->tmpDir)],
            $warnings,
        );
    }

    public function testWarningTurnedIntoAnExceptionIsCaughtAndSentToTheErrorLog(): void
    {
        \file_put_contents($this->tmpDir . '/missing', 'not a directory');
        $logger = $this->logger('missing/exec.log');
        $errorLog = \ini_set('error_log', $this->tmpDir . '/php-errors.log');

        // like the one of Symfony in debug mode, the handler turns warnings into exceptions, unless silenced
        $thrown = [];
        \set_error_handler(static function (int $level, string $message) use (&$thrown): bool {
            if ((\error_reporting() & $level) === 0) {
                return false;
            }

            $thrown[] = $message;

            throw new \ErrorException($message, 0, $level);
        });
        $errorReporting = \error_reporting(\E_ALL);

        try {
            $logger->info('Never throws');
        } finally {
            \error_reporting($errorReporting);
            \restore_error_handler();
            \ini_set('error_log', (string)$errorLog);
        }

        $message = \sprintf('Cannot open job execution log file "%s/missing/exec.log".', $this->tmpDir);
        self::assertSame([$message], $thrown);
        self::assertStringContainsString($message, (string)\file_get_contents($this->tmpDir . '/php-errors.log'));
    }

    public function testClonedLoggerOpensTheFileOnItsOwn(): void
    {
        $logger = $this->logger('exec.log');
        $logger->info('Original');
        $clone = clone $logger;

        unset($logger);
        $clone->info('Clone');

        self::assertSame(
            ['[2026-12-12 13:14:15] INFO: Original []', '[2026-12-12 13:14:15] INFO: Clone []'],
            \iterator_to_array($clone->getLogs()),
        );
    }

    public function testReferenceOutsideTheDirectoryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->logger('../exec.log');
    }

    private function logger(string $reference): FileJobExecutionLogger
    {
        return new FileJobExecutionLogger(new LogDirectory($this->tmpDir), $reference, $this->clock);
    }

    /**
     * @return list<string>
     */
    private function collectWarnings(\Closure $closure): array
    {
        $warnings = [];
        \set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            if ($level === \E_USER_WARNING) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            $closure();
        } finally {
            \restore_error_handler();
        }

        return $warnings;
    }
}
