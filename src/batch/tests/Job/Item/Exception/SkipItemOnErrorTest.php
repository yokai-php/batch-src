<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job\Item\Exception;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use ValueError;
use Yokai\Batch\Exception\LogicException;
use Yokai\Batch\Job\Item\Exception\SkipItemOnError;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\ReportingPolicyInterface;
use Yokai\Batch\Reporting\TieredReportingPolicy;

final class SkipItemOnErrorTest extends TestCase
{
    #[DataProvider('provider')]
    public function test(Throwable $error): void
    {
        $execution = JobExecution::createRoot('123', 'testing', new NullJobExecutionLogger());
        $cause = new SkipItemOnError($error);
        $cause->report($execution, 'itemIndex', 'item');

        self::assertSame(1, $execution->getSummary()->get('errored'));
        self::assertCount(1, $execution->getWarnings());
        self::assertSame('An error occurred.', $execution->getWarnings()[0]->getMessage());
        self::assertSame([], $execution->getWarnings()[0]->getParameters());
        self::assertSame(
            [
                'itemIndex' => 'itemIndex',
                'item' => 'item',
                'class' => $error::class,
                'message' => $error->getMessage(),
                'code' => $error->getCode(),
                'trace' => $error->getTraceAsString(),
            ],
            $execution->getWarnings()[0]->getContext(),
        );
    }

    public function testTraceIsKeptAsThePolicyDecides(): void
    {
        $execution = JobExecution::createRoot(
            '123',
            'testing',
            new NullJobExecutionLogger(),
            reportingPolicy: new TieredReportingPolicy(
                [3 => Detail::Full],
                [],
                [1 => Detail::Full, 2 => Detail::Reduced],
                reducedTraceLines: 1,
            ),
        );
        $error = self::errorWithTrace();
        $cause = new SkipItemOnError($error);
        for ($index = 1; $index <= 4; $index++) {
            $cause->report($execution, $index, new \ArrayObject());
        }

        self::assertSame(4, $execution->getSummary()->get('errored'));
        self::assertSame(4, $execution->countWarnings());
        $warnings = $execution->getWarnings();
        self::assertCount(3, $warnings);

        $context = [
            'item' => \ArrayObject::class,
            'class' => RuntimeException::class,
            'message' => 'Error with a trace',
            'code' => 0,
        ];
        self::assertSame(
            ['itemIndex' => 1] + $context + ['trace' => $error->getTraceAsString()],
            $warnings[0]->getContext(),
        );
        self::assertGreaterThan(1, \substr_count($error->getTraceAsString(), "\n"));
        self::assertSame(
            ['itemIndex' => 2] + $context + ['trace' => \strstr($error->getTraceAsString(), "\n", true) . "\n…"],
            $warnings[1]->getContext(),
        );
        self::assertSame(['itemIndex' => 3] + $context, $warnings[2]->getContext());
    }

    public function testTraceIsNotComputedForAWarningThatIsOnlyCounted(): void
    {
        $policy = new class implements ReportingPolicyInterface {
            public int $traceDetails = 0;

            public function warningDetail(int $rank): Detail
            {
                return $rank === 1 ? Detail::Full : Detail::None;
            }

            public function failureDetail(int $rank): Detail
            {
                return Detail::Full;
            }

            public function traceDetail(int $rank): Detail
            {
                $this->traceDetails++;

                return Detail::Full;
            }

            public function reduceTrace(string $trace): string
            {
                return $trace;
            }

            public function describeItem(mixed $item): string|int|float|bool|null
            {
                return null;
            }
        };
        $execution = JobExecution::createRoot('123', 'testing', new NullJobExecutionLogger(), reportingPolicy: $policy);
        $cause = new SkipItemOnError(new RuntimeException('Error'));
        $cause->report($execution, 1, 'item');
        $cause->report($execution, 2, 'item');

        self::assertSame(2, $execution->getSummary()->get('errored'));
        self::assertSame(2, $execution->countWarnings());
        self::assertSame(1, $policy->traceDetails);
    }

    private static function errorWithTrace(): RuntimeException
    {
        return (fn() => new RuntimeException('Error with a trace'))();
    }

    public static function provider(): \Generator
    {
        yield [new RuntimeException('RuntimeException from SPL')];
        yield [new LogicException('LogicException from library')];
        yield [new ValueError('ValueError from PHP core')];
    }
}
