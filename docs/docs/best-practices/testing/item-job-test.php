<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Job\Item\Exception\SkipItemException;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\ItemProcessorInterface;
use Yokai\Batch\Job\Item\Reader\StaticIterableReader;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Job\Item\Writer\InMemoryWriter;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;

class RejectInvalidEmailProcessor implements ItemProcessorInterface
{
    public function process(mixed $item): mixed
    {
        if (!\is_array($item) || !isset($item['email']) || !\is_string($item['email'])) {
            throw SkipItemException::withWarning($item, 'The row has no email.');
        }

        return \strtolower($item['email']);
    }
}

class ImportEmailsJobTest extends TestCase
{
    public function testInvalidRowsAreSkipped(): void
    {
        $writer = new InMemoryWriter();
        $storage = new InMemoryJobExecutionStorage();
        $clock = new FrozenClock(new DateTimeImmutable('2026-01-01 10:00:00'));
        $job = new ItemJob(
            2,
            new StaticIterableReader([
                ['email' => 'JOHN@example.com'],
                ['name' => 'Jane'],
                ['email' => 'Bob@example.com'],
            ]),
            new RejectInvalidEmailProcessor(),
            $writer,
            new JobExecutionTicker($storage, $clock),
        );
        $executor = new JobExecutor(
            JobRegistry::fromJobArray(['import-emails' => $job]),
            $storage,
            null,
            $clock,
        );

        $execution = JobExecution::createRoot('123', 'import-emails', new NullJobExecutionLogger());
        $executor->execute($execution);

        // The status
        self::assertSame(BatchStatus::Completed, $execution->getStatus());

        // What was written, in total and batch by batch
        self::assertSame(['john@example.com', 'bob@example.com'], $writer->getItems());
        self::assertSame([['john@example.com', 'bob@example.com']], $writer->getBatchItems());

        // The summary
        $summary = $execution->getSummary();
        self::assertSame(3, $summary->get('read'));
        self::assertSame(2, $summary->get('processed'));
        self::assertSame(1, $summary->get('skipped'));
        self::assertSame(2, $summary->get('write'));

        // The warnings
        $warnings = $execution->getWarnings();
        self::assertCount(1, $warnings);
        self::assertSame('The row has no email.', $warnings[0]->getMessage());
        // The item is kept as a representation: an array is encoded in JSON
        self::assertSame(['itemIndex' => 1, 'item' => '{"name":"Jane"}'], $warnings[0]->getContext());

        // The execution was stored
        self::assertSame([$execution], $storage->getExecutions());
    }

    public function testUnexpectedErrorFailsTheJob(): void
    {
        $storage = new InMemoryJobExecutionStorage();
        $clock = new FrozenClock(new DateTimeImmutable('2026-01-01 10:00:00'));
        $job = new ItemJob(
            2,
            new StaticIterableReader([['email' => 'john@example.com']]),
            new class implements ItemProcessorInterface {
                public function process(mixed $item): mixed
                {
                    throw new RuntimeException('Something went wrong.');
                }
            },
            new InMemoryWriter(),
            new JobExecutionTicker($storage, $clock),
        );
        $executor = new JobExecutor(
            JobRegistry::fromJobArray(['import-emails' => $job]),
            $storage,
            null,
            $clock,
        );

        $execution = JobExecution::createRoot('123', 'import-emails', new NullJobExecutionLogger());
        $executor->execute($execution);

        self::assertSame(BatchStatus::Failed, $execution->getStatus());
        self::assertCount(1, $execution->getFailures());
        self::assertSame('Something went wrong.', $execution->getFailures()[0]->getMessage());
    }
}
