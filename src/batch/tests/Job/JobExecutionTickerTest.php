<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WeakReference;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Exception\JobExecutionStoppedException;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Storage\NullJobExecutionStorage;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;
use Yokai\Batch\Tests\Dummy\SpyJobExecutionStorage;

final class JobExecutionTickerTest extends TestCase
{
    private FrozenClock $clock;
    private SpyJobExecutionStorage $storage;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
        // Each store is recorded as "<job name>@<seconds since 00:00:00>"
        $this->storage = new SpyJobExecutionStorage(
            fn(JobExecution $execution) => $execution->getJobName() . '@' . $this->clock->now()->format('s.u'),
        );
    }

    public function testIntervalZeroStoresOnEachCall(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock, 0);
        $execution = self::execution('import');

        $ticker->tick($execution);
        $ticker->tick($execution);
        $this->clock->advance('PT1S');
        $ticker->tick($execution);

        self::assertSame(['import@00.000000', 'import@00.000000', 'import@01.000000'], $this->storage->getStored());
    }

    public function testStoresAtMostOncePerInterval(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock);
        $execution = self::execution('import');

        // A call every 2 seconds, with the default interval of 5 seconds
        for ($seconds = 0; $seconds <= 20; $seconds += 2) {
            $ticker->tick($execution);
            $this->clock->advance('PT2S');
        }

        // The time is counted from the first call, the execution was not started
        self::assertSame(['import@06.000000', 'import@12.000000', 'import@18.000000'], $this->storage->getStored());
    }

    public function testCountsFromTheStartOfTheRootExecution(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock);
        $execution = self::execution('import');
        $execution->setStartTime($this->clock->now());

        $this->clock->advance('PT4S');
        $ticker->tick($execution);
        $this->clock->advance('PT1S');
        $ticker->tick($execution);

        self::assertSame(['import@05.000000'], $this->storage->getStored());
    }

    public function testFractionOfSecond(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock, 0.5);
        $execution = self::execution('import');

        $ticker->tick($execution);
        $this->clock->set(new DateTimeImmutable('2026-01-01T00:00:00.4+00:00'));
        $ticker->tick($execution);
        $this->clock->set(new DateTimeImmutable('2026-01-01T00:00:00.5+00:00'));
        $ticker->tick($execution);

        self::assertSame(['import@00.500000'], $this->storage->getStored());
    }

    public function testForceStoresAndRestartsTheInterval(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock);
        $execution = self::execution('import');

        $ticker->tick($execution, force: true);
        $ticker->tick($execution, force: true);
        $this->clock->advance('PT4S');
        $ticker->tick($execution, force: true);
        $this->clock->advance('PT4S');
        $ticker->tick($execution);
        $this->clock->advance('PT1S');
        $ticker->tick($execution);

        self::assertSame(
            ['import@00.000000', 'import@00.000000', 'import@04.000000', 'import@09.000000'],
            $this->storage->getStored(),
        );
    }

    public function testIntervalPerJob(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock, 5, ['import' => 1, 'export' => 0]);
        $import = self::execution('import');
        $export = self::execution('export');
        $other = self::execution('other');

        foreach ([0, 1, 1, 1, 1, 1] as $seconds) {
            $this->clock->advance(\sprintf('PT%dS', $seconds));
            $ticker->tick($import);
            $ticker->tick($export);
            $ticker->tick($other);
        }

        self::assertSame(
            [
                'export@00.000000',
                'import@01.000000',
                'export@01.000000',
                'import@02.000000',
                'export@02.000000',
                'import@03.000000',
                'export@03.000000',
                'import@04.000000',
                'export@04.000000',
                'import@05.000000',
                'export@05.000000',
                'other@05.000000',
            ],
            $this->storage->getStored(),
        );
    }

    public function testChildExecutionStoresItsRootWithTheClosestInterval(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock, 5, ['parent' => 1, 'slow' => 10]);
        $parent = self::execution('parent');
        $parent->addChildExecution($child = $parent->createChildExecution('child'));
        $child->addChildExecution($grandChild = $child->createChildExecution('grand-child'));
        $parent->addChildExecution($slow = $parent->createChildExecution('slow'));

        // The grand child has no interval, neither has its parent: the root one applies
        $ticker->tick($grandChild);
        $this->clock->advance('PT1S');
        $ticker->tick($grandChild);
        // The slow child has its own interval: 1 second is not enough, but 10 are
        $this->clock->advance('PT1S');
        $ticker->tick($slow);
        $this->clock->advance('PT9S');
        $ticker->tick($slow);

        self::assertSame(['parent@01.000000', 'parent@11.000000'], $this->storage->getStored());
    }

    public function testRecordsASignOfLifeOnTheRootEachTimeItStores(): void
    {
        // Each store is recorded with the heartbeat of the root execution, at the time of the write
        $storage = new SpyJobExecutionStorage(
            fn(JobExecution $execution) => $execution->getHeartbeatAt()?->format('i:s'),
        );
        $ticker = new JobExecutionTicker($storage, $this->clock);
        $parent = self::execution('parent');
        $parent->addChildExecution($child = $parent->createChildExecution('child'));

        $ticker->tick($child);
        self::assertNull($parent->getHeartbeatAt(), 'Not stored: no sign of life');
        $this->clock->advance('PT5S');
        $ticker->tick($child);
        $this->clock->advance('PT4S');
        $ticker->tick($child);
        $this->clock->advance('PT1S');
        $ticker->tick($child, force: true);

        self::assertSame(['00:05', '00:10'], $storage->getStored());
        self::assertSame($this->clock->now()->getTimestamp(), $parent->getHeartbeatAt()?->getTimestamp());
        self::assertNull($child->getHeartbeatAt(), 'Only the root execution has a heartbeat');
    }

    public function testTheSignOfLifeIsInTheDefaultTimezone(): void
    {
        $timezone = \date_default_timezone_get();
        \date_default_timezone_set('America/New_York');

        try {
            $ticker = new JobExecutionTicker($this->storage, $this->clock, 0);
            $execution = self::execution('import');
            $ticker->tick($execution);
        } finally {
            \date_default_timezone_set($timezone);
        }

        self::assertSame('2025-12-31T19:00:00-05:00', $execution->getHeartbeatAt()?->format(DATE_ATOM));
    }

    public function testAJobExecutionThatHasEndedElsewhereIsLetThrough(): void
    {
        $execution = self::execution('import');
        $storage = new InMemoryJobExecutionStorage(
            JobExecution::createRoot($execution->getId(), 'import', new NullJobExecutionLogger(), BatchStatus::Failed),
        );
        $ticker = new JobExecutionTicker($storage, $this->clock, 0);
        $execution->setStatus(BatchStatus::Running);

        $this->expectException(JobExecutionAlreadyFinishedException::class);
        $ticker->tick($execution, stoppable: false);
    }

    public function testSuccessiveExecutionsAreCountedApart(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock);
        $first = self::execution('import');
        $ticker->tick($first);
        $this->clock->advance('PT4S');
        $ticker->tick($first, force: true);

        // The next execution of the same job does not inherit the time of the previous one
        $this->clock->advance('PT1S');
        $second = self::execution('import');
        $ticker->tick($second);
        $this->clock->advance('PT4S');
        $ticker->tick($second);
        $this->clock->advance('PT1S');
        $ticker->tick($second);

        self::assertSame(['import@04.000000', 'import@10.000000'], $this->storage->getStored());
    }

    public function testClockGoingBackInTime(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock);
        $execution = self::execution('import');
        // The execution started 1 second after the time of the clock of the ticker
        $execution->setStartTime(new DateTimeImmutable('2026-01-01T00:00:01+00:00'));

        // Stored, and counted from now
        $ticker->tick($execution);
        $this->clock->advance('PT4S');
        $ticker->tick($execution);
        $this->clock->advance('PT1S');
        $ticker->tick($execution);
        // The clock goes back 1 hour: stored, and counted from now
        $this->clock->set(new DateTimeImmutable('2025-12-31T23:00:00+00:00'));
        $ticker->tick($execution);
        $this->clock->advance('PT2S');
        $ticker->tick($execution);
        $this->clock->advance('PT3S');
        $ticker->tick($execution);

        self::assertSame(
            ['import@00.000000', 'import@05.000000', 'import@00.000000', 'import@05.000000'],
            $this->storage->getStored(),
        );
    }

    public function testIntervalZeroWithAClockGoingBackInTime(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock, 0);
        $execution = self::execution('import');
        $execution->setStartTime(new DateTimeImmutable('2026-01-01T00:00:01+00:00'));

        $ticker->tick($execution);
        $ticker->tick($execution);

        self::assertSame(['import@00.000000', 'import@00.000000'], $this->storage->getStored());
    }

    public function testDoesNotRetainExecutions(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock, 0);
        $execution = self::execution('import');
        $ticker->tick($execution);
        $reference = WeakReference::create($execution);

        unset($execution);
        \gc_collect_cycles();

        self::assertNull($reference->get());
    }

    public function testChecksTheStopRequestEachTimeItStores(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock);
        $execution = self::execution('import');

        $ticker->tick($execution);
        $this->clock->advance('PT5S');
        $ticker->tick($execution);
        $ticker->tick($execution, force: true);

        // Checked only when stored: not on the first call, within the interval
        self::assertSame(['import@05.000000', 'import@05.000000'], $this->storage->getStored());
        self::assertSame(2, $this->storage->getStopChecks());
    }

    public function testStopsWhenAStopWasRequested(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock, 0);
        $parent = self::execution('parent');
        $parent->addChildExecution($child = $parent->createChildExecution('child'));
        $ticker->tick($child);
        $this->storage->requestStop('parent', $parent->getId(), $this->clock->now());

        try {
            $ticker->tick($child);
            self::fail('The job should have stopped');
        } catch (JobExecutionStoppedException $exception) {
            self::assertSame(
                \sprintf('Job execution "%s" of job "parent" was stopped on request.', $parent->getId()),
                $exception->getMessage(),
            );
        }

        // The progress was stored before stopping
        self::assertSame(['parent@00.000000', 'parent@00.000000'], $this->storage->getStored());
    }

    public function testDoesNotStopWhenTheJobCannotStop(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock, 0);
        $execution = self::execution('import');
        $this->storage->requestStop('import', $execution->getId(), $this->clock->now());

        $ticker->tick($execution, force: true, stoppable: false);

        self::assertSame(['import@00.000000'], $this->storage->getStored());
        self::assertSame(0, $this->storage->getStopChecks());
    }

    public function testIsStopRequestedWhateverTheInterval(): void
    {
        $ticker = new JobExecutionTicker($this->storage, $this->clock);
        $parent = self::execution('parent');
        $parent->addChildExecution($child = $parent->createChildExecution('child'));

        self::assertFalse($ticker->isStopRequested($child));
        $this->storage->requestStop('parent', $parent->getId(), $this->clock->now());
        self::assertTrue($ticker->isStopRequested($child));

        self::assertSame([], $this->storage->getStored());
        self::assertSame(2, $this->storage->getStopChecks());
    }

    public function testNoStopWithAStorageThatDoesNotKeepTheRequests(): void
    {
        $ticker = new JobExecutionTicker(new NullJobExecutionStorage(), $this->clock, 0);
        $execution = self::execution('import');

        $ticker->tick($execution);

        self::assertFalse($ticker->isStopRequested($execution));
    }

    #[DataProvider('negativeIntervals')]
    public function testNegativeInterval(int|float $default, array $intervals, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new JobExecutionTicker($this->storage, $this->clock, $default, $intervals);
    }

    public static function negativeIntervals(): \Generator
    {
        yield 'Default' => [-1, [], 'The interval must be a finite number of seconds, positive or 0, got -1.'];
        yield 'Per job' => [
            5,
            ['import' => 1, 'export' => -0.5],
            'The interval of job "export" must be a finite number of seconds, positive or 0, got -0.5.',
        ];
        yield 'Infinite' => [\INF, [], 'The interval must be a finite number of seconds, positive or 0, got INF.'];
        yield 'Not a number' => [
            5,
            ['import' => \NAN],
            'The interval of job "import" must be a finite number of seconds, positive or 0, got NAN.',
        ];
    }

    private static function execution(string $jobName): JobExecution
    {
        return JobExecution::createRoot(\uniqid(), $jobName, new NullJobExecutionLogger());
    }
}
