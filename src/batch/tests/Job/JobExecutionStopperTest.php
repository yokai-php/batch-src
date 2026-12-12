<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\CannotStopJobExecutionException;
use Yokai\Batch\Job\Item\ItemBatch;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Reader\StaticIterableReader;
use Yokai\Batch\Job\Item\Writer\CallbackWriter;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;

final class JobExecutionStopperTest extends TestCase
{
    private FrozenClock $clock;
    private InMemoryJobExecutionStorage $storage;
    private JobExecutionStopper $stopper;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-12 13:00:00'));
        $this->storage = new InMemoryJobExecutionStorage();
        $this->stopper = new JobExecutionStopper($this->storage, $this->clock);
    }

    public function testStopsAPendingExecution(): void
    {
        $this->storage->store($execution = $this->execution(BatchStatus::Pending));

        $this->stopper->stop($execution);

        $stored = $this->storage->retrieve('export', '123');
        self::assertSame(BatchStatus::Stopped, $stored->getStatus());
        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:00'), $stored->getEndTime());
        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:00'), $stored->getStopRequestedAt());
        self::assertStringContainsString(
            'INFO: Job stopped before it started {"job":"export"}',
            $stored->getLogger()->getLogsContent(),
        );

        // A worker that receives it does not execute it
        $job = $this->createMock(JobInterface::class);
        $job->expects($this->never())->method('execute');
        (new JobExecutor(JobRegistry::fromJobArray(['export' => $job]), $this->storage, null, $this->clock))
            ->execute($stored);
    }

    public function testRequestsARunningExecutionToStop(): void
    {
        $this->storage->store($execution = $this->execution(BatchStatus::Running));

        $this->stopper->stop($execution);

        $stored = $this->storage->retrieve('export', '123');
        self::assertSame(BatchStatus::Running, $stored->getStatus());
        self::assertNull($stored->getEndTime());
        self::assertTrue($this->storage->isStopRequested('export', '123'));
        self::assertEquals(new DateTimeImmutable('2026-12-12 13:00:00'), $stored->getStopRequestedAt());
    }

    public function testStopsTheRootOfAChildExecution(): void
    {
        $execution = $this->execution(BatchStatus::Running);
        $execution->addChildExecution($child = $execution->createChildExecution('upload'));
        $this->storage->store($execution);

        $this->stopper->stop($child);

        self::assertTrue($this->storage->isStopRequested('export', '123'));
    }

    #[DataProvider('ended')]
    public function testCannotStopAnExecutionThatHasEnded(BatchStatus $status): void
    {
        $this->storage->store($execution = $this->execution($status));

        try {
            $this->stopper->stop($execution);
            self::fail('The execution should not be stopped');
        } catch (CannotStopJobExecutionException $exception) {
            self::assertSame(
                \sprintf(
                    'Job execution "123" of job "export" cannot be stopped: it has already ended, with the %s status.',
                    $status->name,
                ),
                $exception->getMessage(),
            );
        }

        self::assertFalse($this->storage->isStopRequested('export', '123'));
        self::assertSame($status, $this->storage->retrieve('export', '123')->getStatus());
    }

    public static function ended(): \Generator
    {
        foreach ([
            BatchStatus::Completed,
            BatchStatus::Stopped,
            BatchStatus::Abandoned,
            BatchStatus::Failed,
        ] as $status) {
            yield $status->name => [$status];
        }
    }

    public function testStopsAnItemJobThatIsRunning(): void
    {
        $writes = 0;
        $job = new ItemJob(
            2,
            new StaticIterableReader(\range(1, 10)),
            new NullProcessor(),
            new CallbackWriter(function (ItemBatch $items) use (&$writes): void {
                if (++$writes === 2) {
                    // Requested from another process, while the second batch is written
                    $this->stopper->stop($this->storage->retrieve('export', '123'));
                }
            }),
            new JobExecutionTicker($this->storage, $this->clock, 0),
        );
        $execution = $this->execution(BatchStatus::Pending);

        (new JobExecutor(JobRegistry::fromJobArray(['export' => $job]), $this->storage, null, $this->clock))
            ->execute($execution);

        self::assertSame(BatchStatus::Stopped, $execution->getStatus());
        self::assertSame(4, $execution->getSummary()->get('write'));
        self::assertSame([], $execution->getFailures());
        self::assertSame(BatchStatus::Stopped, $this->storage->retrieve('export', '123')->getStatus());
    }

    private function execution(BatchStatus $status): JobExecution
    {
        return JobExecution::createRoot('123', 'export', new InMemoryJobExecutionLogger($this->clock), $status);
    }
}
