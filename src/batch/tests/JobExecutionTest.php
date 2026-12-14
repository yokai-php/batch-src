<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\ImmutablePropertyException;
use Yokai\Batch\Exception\UndefinedJobParameterException;
use Yokai\Batch\Failure;
use Yokai\Batch\JobExecution;
use Yokai\Batch\JobParameters;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\JobExecutionLoggerInterface;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\TieredWarningPolicy;
use Yokai\Batch\Summary;
use Yokai\Batch\Warning;

final class JobExecutionTest extends TestCase
{
    public function testConstruct(): void
    {
        $fullJobExecution = JobExecution::createChild(
            $parent = JobExecution::createRoot(
                '123456789',
                'parent',
                new InMemoryJobExecutionLogger(new SystemClock())
            ),
            'export',
            $status = BatchStatus::Stopped,
            $parameters = new JobParameters(),
            $summary = new Summary(),
        );
        $fullJobExecution->setStartTime($startTime = new \DateTimeImmutable());
        $fullJobExecution->setEndTime($endTime = new \DateTime());
        $minimalJobExecution = JobExecution::createRoot(
            '987654321',
            'import',
            new InMemoryJobExecutionLogger(new SystemClock())
        );

        self::assertSame($parent, $parent->getRootExecution());

        self::assertSame($parent, $fullJobExecution->getParentExecution());
        self::assertSame($parent, $fullJobExecution->getRootExecution());
        self::assertSame('123456789', $fullJobExecution->getId());
        self::assertSame('export', $fullJobExecution->getJobName());
        self::assertSame($status, $fullJobExecution->getStatus());
        self::assertSame($parameters, $fullJobExecution->getParameters());
        self::assertSame($summary, $fullJobExecution->getSummary());
        self::assertSame($startTime, $fullJobExecution->getStartTime());
        self::assertSame($endTime, $fullJobExecution->getEndTime());

        self::assertSame($minimalJobExecution, $minimalJobExecution->getRootExecution());
        self::assertSame('987654321', $minimalJobExecution->getId());
        self::assertSame('import', $minimalJobExecution->getJobName());
        self::assertSame(BatchStatus::Pending, $minimalJobExecution->getStatus());
        self::assertNotSame($parameters, $minimalJobExecution->getParameters());
        self::assertInstanceOf(JobParameters::class, $minimalJobExecution->getParameters());
        self::assertNotSame($summary, $minimalJobExecution->getSummary());
        self::assertInstanceOf(Summary::class, $minimalJobExecution->getSummary());
        self::assertNotSame($startTime, $minimalJobExecution->getStartTime());
        self::assertNull($minimalJobExecution->getStartTime());
        self::assertNotSame($endTime, $minimalJobExecution->getEndTime());
        self::assertNull($minimalJobExecution->getEndTime());
    }

    public function testGetParameter(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock()),
            null,
            new JobParameters(
                ['null' => null, 'string' => 'foo', 'array' => [], 'bool' => false, 'int' => 0, 'float' => 0.000],
            ),
        );

        self::assertNull($jobExecution->getParameter('null'));
        self::assertSame('foo', $jobExecution->getParameter('string'));
        self::assertSame([], $jobExecution->getParameter('array'));
        self::assertFalse($jobExecution->getParameter('bool'));
        self::assertSame(0, $jobExecution->getParameter('int'));
        self::assertSame(0.000, $jobExecution->getParameter('float'));
    }

    public function testGetUndefinedParameter(): void
    {
        $this->expectException(UndefinedJobParameterException::class);

        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock()),
            null,
            new JobParameters(
                ['null' => null, 'string' => 'foo', 'array' => [], 'bool' => false, 'int' => 0, 'float' => 0.000],
            ),
        );

        $jobExecution->getParameter('notset');
    }

    public function testInitStartTime(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        self::assertNull($jobExecution->getStartTime());
        $jobExecution->setStartTime($time = new \DateTime());
        self::assertSame($time, $jobExecution->getStartTime());
    }

    public function testStartTimeIsImmutable(): void
    {
        $this->expectException(ImmutablePropertyException::class);

        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        $jobExecution->setStartTime(new \DateTime());
        $jobExecution->setStartTime(new \DateTime());
    }

    public function testInitEndTime(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        self::assertNull($jobExecution->getEndTime());
        $jobExecution->setEndTime($time = new \DateTime());
        self::assertSame($time, $jobExecution->getEndTime());
    }

    public function testEndTimeIsImmutable(): void
    {
        $this->expectException(ImmutablePropertyException::class);

        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        $jobExecution->setEndTime(new \DateTime());
        $jobExecution->setEndTime(new \DateTime());
    }

    public function testInitLaunchedAt(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        self::assertNull($jobExecution->getLaunchedAt());
        $jobExecution->setLaunchedAt($time = new \DateTimeImmutable());
        self::assertSame($time, $jobExecution->getLaunchedAt());
    }

    public function testLaunchedAtIsImmutable(): void
    {
        $this->expectException(ImmutablePropertyException::class);

        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        $jobExecution->setLaunchedAt(new \DateTimeImmutable());
        $jobExecution->setLaunchedAt(new \DateTimeImmutable());
    }

    public function testChangeStatus(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        self::assertSame(BatchStatus::Pending, $jobExecution->getStatus());
        $jobExecution->setStatus(BatchStatus::Completed);
        self::assertSame(BatchStatus::Completed, $jobExecution->getStatus());
    }

    public function testManipulatesFailures(): void
    {
        $failureMessage = fn(Failure $failure): string => $failure->getMessage();
        $failureToString = fn(Failure $failure): string => (string)$failure;

        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        self::assertSame([], \array_map($failureMessage, $jobExecution->getFailures()));
        self::assertSame([], \array_map($failureMessage, $jobExecution->getAllFailures()));
        $jobExecution->addFailureException(new \Exception('Job Failure'));
        self::assertSame(['Job Failure'], \array_map($failureMessage, $jobExecution->getFailures()));
        self::assertSame(['Job Failure'], \array_map($failureMessage, $jobExecution->getAllFailures()));

        $jobExecution->addChildExecution($prepareJobExecution = $jobExecution->createChildExecution('prepare'));
        $jobExecution->addChildExecution($exportJobExecution = $jobExecution->createChildExecution('export'));
        $prepareJobExecution->addFailureException(new \Exception('Prepare Job Failure'));
        $exportJobExecution->addFailureException(new \Exception('Export Job Failure'));

        self::assertSame(['Job Failure'], \array_map($failureMessage, $jobExecution->getFailures()));
        self::assertSame(
            ['Job Failure', 'Prepare Job Failure', 'Export Job Failure'],
            \array_map($failureMessage, $jobExecution->getAllFailures()),
        );
        self::assertSame(
            ['Job Failure', 'Prepare Job Failure', 'Export Job Failure'],
            \array_map($failureToString, $jobExecution->getAllFailures()),
        );

        $logs = $jobExecution->getLogger()->getLogsContent();
        self::assertStringContainsString('ERROR: Job Failure', $logs);
        self::assertStringContainsString('ERROR: Prepare Job Failure', $logs);
        self::assertStringContainsString('ERROR: Export Job Failure', $logs);
    }

    public function testManipulatesWarnings(): void
    {
        $warningMessage = fn(Warning $warning): string => $warning->getMessage();
        $warningToString = fn(Warning $warning): string => (string)$warning;

        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock())
        );
        self::assertSame([], \array_map($warningMessage, $jobExecution->getWarnings()));
        self::assertSame([], \array_map($warningMessage, $jobExecution->getAllWarnings()));
        $jobExecution->addWarning(new Warning('Job Warning', [], ['foo' => 'FOO']));
        self::assertSame(['Job Warning'], \array_map($warningMessage, $jobExecution->getWarnings()));
        self::assertSame(['Job Warning'], \array_map($warningMessage, $jobExecution->getAllWarnings()));

        $jobExecution->addChildExecution($prepareChildExecution = $jobExecution->createChildExecution('prepare'));
        $jobExecution->addChildExecution($exportChildExecution = $jobExecution->createChildExecution('export'));
        $prepareChildExecution->addWarning(new Warning('Prepare Job Warning'));
        $exportChildExecution->addWarning(new Warning('Export Job Warning', [], ['bar' => 'BAR']));

        self::assertSame(['Job Warning'], \array_map($warningMessage, $jobExecution->getWarnings()));
        self::assertSame(
            ['Job Warning', 'Prepare Job Warning', 'Export Job Warning'],
            \array_map($warningMessage, $jobExecution->getAllWarnings()),
        );
        self::assertSame(
            ['Job Warning', 'Prepare Job Warning', 'Export Job Warning'],
            \array_map($warningToString, $jobExecution->getAllWarnings()),
        );

        $logs = $jobExecution->getLogger()->getLogsContent();
        // Warnings are logged without their context
        self::assertStringContainsString('WARNING: Job Warning []', $logs);
        self::assertStringContainsString('WARNING: Prepare Job Warning []', $logs);
        self::assertStringContainsString('WARNING: Export Job Warning []', $logs);

        self::assertSame(1, $jobExecution->countWarnings());
        self::assertSame(3, $jobExecution->countAllWarnings());
        self::assertSame(1, $jobExecution->getSummary()->get('warnings'));
        self::assertSame(1, $prepareChildExecution->getSummary()->get('warnings'));
    }

    public function testWarningPolicy(): void
    {
        $root = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());
        self::assertEquals(TieredWarningPolicy::default(), $root->getWarningPolicy());

        $policy = TieredWarningPolicy::unbounded();
        $root = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger(), warningPolicy: $policy);
        $root->addChildExecution($child = $root->createChildExecution('prepare'));
        $child->addChildExecution($grandChild = $child->createChildExecution('download'));
        self::assertSame($policy, $root->getWarningPolicy());
        self::assertSame($policy, $child->getWarningPolicy());
        self::assertSame($policy, $grandChild->getWarningPolicy());

        $root->setWarningPolicy($otherPolicy = new TieredWarningPolicy([], []));
        self::assertSame($otherPolicy, $root->getWarningPolicy());
        self::assertSame($otherPolicy, $child->getWarningPolicy());
        self::assertSame($otherPolicy, $grandChild->getWarningPolicy());
        self::assertSame($otherPolicy, $root->createChildExecution('export')->getWarningPolicy());
    }

    public function testWarningsAreKeptAsThePolicyDecides(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock()),
            warningPolicy: new TieredWarningPolicy([2 => Detail::Full, 4 => Detail::Reduced], []),
        );
        for ($rank = 1; $rank <= 6; $rank++) {
            $context = ['rank' => $rank, 'row' => ['a', 'b'], 'object' => new \ArrayObject()];
            $jobExecution->addWarning(new Warning("Warning $rank", [], $context));
        }
        $jobExecution->addWarning(new Warning('Warning 7', [], ['itemIndex' => 'SKU-007', 'row' => ['a', 'b']]));

        self::assertSame(7, $jobExecution->countWarnings());
        self::assertSame(7, $jobExecution->countAllWarnings());
        self::assertSame(7, $jobExecution->getSummary()->get('warnings'));
        self::assertSame(
            ['Warning 1', 'Warning 2', 'Warning 3', 'Warning 4'],
            \array_map(fn(Warning $warning) => $warning->getMessage(), $jobExecution->getWarnings()),
        );
        $full = ['row' => ['a', 'b'], 'object' => 'ArrayObject'];
        $reduced = ['row' => '["a","b"]', 'object' => 'ArrayObject'];
        self::assertSame(['rank' => 1] + $full, $jobExecution->getWarnings()[0]->getContext());
        self::assertSame(['rank' => 2] + $full, $jobExecution->getWarnings()[1]->getContext());
        self::assertSame(['rank' => 3] + $reduced, $jobExecution->getWarnings()[2]->getContext());
        self::assertSame(['rank' => 4] + $reduced, $jobExecution->getWarnings()[3]->getContext());

        // Every warning is logged as a short mention, whether it is kept or only counted
        $logs = $jobExecution->getLogger()->getLogsContent();
        self::assertStringContainsString('WARNING: Warning 1 []', $logs);
        self::assertStringContainsString('WARNING: Warning 3 []', $logs);
        self::assertStringContainsString('WARNING: Warning 5 []', $logs);
        self::assertStringContainsString('WARNING: Warning 6 []', $logs);
        self::assertStringContainsString('WARNING: Warning 7 on item SKU-007. []', $logs);
        self::assertStringNotContainsString('rank', $logs);
    }

    public function testMemoryUsedByWarningsIsBounded(): void
    {
        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());
        $item = new \ArrayObject(\array_fill(0, 100, \str_repeat('x', 100)));
        for ($index = 0; $index < 5000; $index++) {
            $jobExecution->addWarning(
                new Warning(
                    'Invalid item.',
                    [],
                    $jobExecution->describeSkippedItem($index, $item) + ['row' => \array_fill(0, 100, 'value')],
                ),
            );
        }

        self::assertSame(5000, $jobExecution->countWarnings());
        // The default warning policy keeps 1,000 warnings, with scalar values only
        self::assertCount(1000, $jobExecution->getWarnings());
        foreach ($jobExecution->getWarnings() as $warning) {
            foreach ($warning->getContext() as $value) {
                self::assertTrue($value === null || \is_scalar($value));
            }
        }
        // Less than 2 KB per warning kept, whatever the size of the item
        self::assertLessThan(1000 * 2048, \strlen(\serialize($jobExecution->getWarnings())));
    }

    public function testWarningsDoNotKeepTheItemAlive(): void
    {
        foreach ([TieredWarningPolicy::unbounded(), TieredWarningPolicy::default()] as $policy) {
            $jobExecution = JobExecution::createRoot(
                '123456789',
                'export',
                new InMemoryJobExecutionLogger(new SystemClock()),
                warningPolicy: $policy,
            );
            $item = new \ArrayObject(['sku' => 'SKU-001']);
            $reference = \WeakReference::create($item);
            $jobExecution->addWarning(
                new Warning(
                    'Invalid item.',
                    [],
                    $jobExecution->describeSkippedItem(1, $item) + ['entity' => $item, 'nested' => [$item]],
                ),
            );

            unset($item);
            \gc_collect_cycles();
            self::assertNull($reference->get(), 'The item is not kept alive by the job execution');
            self::assertCount(1, $jobExecution->getWarnings());
        }
    }

    #[DataProvider('warningMentions')]
    public function testWarningsAreLoggedAsAShortMention(Warning $warning, string $mention): void
    {
        $logger = $this->createMock(JobExecutionLoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with($mention, []);

        $jobExecution = JobExecution::createRoot('123456789', 'export', $logger);
        $jobExecution->addWarning($warning);

        self::assertCount(1, $jobExecution->getWarnings());
    }

    public static function warningMentions(): \Generator
    {
        $error = ['class' => \RuntimeException::class, 'message' => 'Boom', 'code' => 0, 'trace' => '#0 {main}'];
        yield 'Item index' => [
            new Warning('An error occurred.', [], ['itemIndex' => 120, 'item' => '{"sku":"SKU-120"}'] + $error),
            'An error occurred on item 120.',
        ];
        yield 'Item index zero' => [
            new Warning('An error occurred.', [], ['itemIndex' => 0]),
            'An error occurred on item 0.',
        ];
        yield 'Item index string' => [
            new Warning('An error occurred.', [], ['itemIndex' => 'SKU-007']),
            'An error occurred on item SKU-007.',
        ];
        yield 'Message without final dot' => [
            new Warning('Invalid row', [], ['itemIndex' => 3]),
            'Invalid row on item 3.',
        ];
        yield 'Message with parameters' => [
            new Warning('Unknown country "%country%".', ['%country%' => 'XX'], ['itemIndex' => 5]),
            'Unknown country "XX" on item 5.',
        ];
        yield 'Without item index' => [
            new Warning('Duplicate rows.', [], ['table' => 'product', 'identity' => ['sku' => 'SKU-001']]),
            'Duplicate rows.',
        ];
        yield 'Message ending with blank characters' => [
            new Warning("Trailing.\n", [], ['itemIndex' => 3]),
            'Trailing on item 3.',
        ];
        yield 'Empty item index' => [
            new Warning('An error occurred.', [], ['itemIndex' => '']),
            'An error occurred.',
        ];
        yield 'Item index of another type' => [
            new Warning('Invalid row.', [], ['itemIndex' => 1.5]),
            'Invalid row.',
        ];
    }

    public function testRestoreFailuresAndWarnings(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new InMemoryJobExecutionLogger(new SystemClock()),
            warningPolicy: new TieredWarningPolicy([], []),
            failures: [$failure = new Failure(\RuntimeException::class, 'Restored', 0)],
            warnings: [$warning = new Warning('Restored', [], ['row' => ['a', 'b']])],
        );
        $child = JobExecution::createChild(
            $jobExecution,
            'prepare',
            // The keys are dropped: failures and warnings are lists
            failures: ['a' => $childFailure = new Failure(\RuntimeException::class, 'Restored in child', 0)],
            warnings: ['b' => $childWarning = new Warning('Restored in child', [], ['row' => ['a', 'b']])],
        );

        // Not counted (the count is restored with the summary), not changed, not logged
        self::assertSame([$failure], $jobExecution->getFailures());
        self::assertSame([$warning], $jobExecution->getWarnings());
        self::assertSame([$childFailure], $child->getFailures());
        self::assertSame([$childWarning], $child->getWarnings());
        self::assertFalse($jobExecution->getSummary()->has('warnings'));
        self::assertFalse($child->getSummary()->has('warnings'));
        self::assertSame('', $jobExecution->getLogger()->getLogsContent());

        // Without a count in the summary (execution stored before 1.0), the warnings kept are counted
        self::assertSame(1, $jobExecution->countWarnings());
        $jobExecution->addWarning(new Warning('Added'));
        self::assertSame(2, $jobExecution->countWarnings());
        self::assertSame(2, $jobExecution->getSummary()->get('warnings'));
        self::assertCount(1, $jobExecution->getWarnings());
    }

    public function testDescribeSkippedItem(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123456789',
            'export',
            new NullJobExecutionLogger(),
            warningPolicy: new TieredWarningPolicy([1 => Detail::Full, 2 => Detail::Reduced], []),
        );

        self::assertSame(
            ['itemIndex' => 0, 'item' => '{"sku":"SKU-001"}'],
            $jobExecution->describeSkippedItem(0, ['sku' => 'SKU-001']),
        );
        $jobExecution->addWarning(new Warning('First'));
        self::assertSame(
            ['itemIndex' => 'SKU-002', 'item' => 'ArrayObject'],
            $jobExecution->describeSkippedItem('SKU-002', new \ArrayObject()),
        );
        $jobExecution->addWarning(new Warning('Second'));
        // The next warning is only counted: the item is not described
        self::assertSame(['itemIndex' => 3], $jobExecution->describeSkippedItem(3, ['sku' => 'SKU-003']));
    }

    public function testComputesDuration(): void
    {
        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());
        self::assertNull($jobExecution->getDuration(), 'Not started');

        $jobExecution->setStartTime(\DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2019-01-01 10:00:00'));
        self::assertNull($jobExecution->getDuration(), 'Not ended');

        $jobExecution->setEndTime(\DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2019-01-01 17:30:15'));
        self::assertSame(
            '07h 30m 15s',
            $jobExecution->getDuration()?->format('%Hh %Im %Ss'),
        );
    }

    public function testDurationNeedsAStartTime(): void
    {
        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());
        $jobExecution->setEndTime(\DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2019-01-01 17:30:15'));

        self::assertNull($jobExecution->getDuration());
    }
}
