<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Reporting;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\TieredReportingPolicy;

final class TieredReportingPolicyTest extends TestCase
{
    public function testThresholds(): void
    {
        // Thresholds are sorted by rank, whatever the order they are given in
        $policy = new TieredReportingPolicy(
            [1000 => Detail::Reduced, 100 => Detail::Full],
            [20 => Detail::Reduced, 3 => Detail::Full],
            [5 => Detail::Reduced, 2 => Detail::Full],
        );

        self::assertSame(Detail::Full, $policy->warningDetail(1));
        self::assertSame(Detail::Full, $policy->warningDetail(100));
        self::assertSame(Detail::Reduced, $policy->warningDetail(101));
        self::assertSame(Detail::Reduced, $policy->warningDetail(1000));
        self::assertSame(Detail::None, $policy->warningDetail(1001));
        self::assertSame(Detail::None, $policy->warningDetail(\PHP_INT_MAX));

        self::assertSame(Detail::Full, $policy->failureDetail(3));
        self::assertSame(Detail::Reduced, $policy->failureDetail(4));
        self::assertSame(Detail::Reduced, $policy->failureDetail(20));
        self::assertSame(Detail::None, $policy->failureDetail(21));

        self::assertSame(Detail::Full, $policy->traceDetail(2));
        self::assertSame(Detail::Reduced, $policy->traceDetail(3));
        self::assertSame(Detail::Reduced, $policy->traceDetail(5));
        self::assertSame(Detail::None, $policy->traceDetail(6));
    }

    public function testNoThreshold(): void
    {
        $policy = new TieredReportingPolicy([], [], []);

        self::assertSame(Detail::None, $policy->warningDetail(1));
        self::assertSame(Detail::None, $policy->failureDetail(1));
        self::assertSame(Detail::None, $policy->traceDetail(1));
    }

    public function testDefault(): void
    {
        $policy = TieredReportingPolicy::default();

        self::assertSame(Detail::Reduced, $policy->warningDetail(1));
        self::assertSame(Detail::Reduced, $policy->warningDetail(1000));
        self::assertSame(Detail::None, $policy->warningDetail(1001));

        self::assertSame(Detail::Full, $policy->failureDetail(1));
        self::assertSame(Detail::Full, $policy->failureDetail(10));
        self::assertSame(Detail::Reduced, $policy->failureDetail(11));
        self::assertSame(Detail::Reduced, $policy->failureDetail(100));
        self::assertSame(Detail::None, $policy->failureDetail(101));

        self::assertSame(Detail::Full, $policy->traceDetail(1));
        self::assertSame(Detail::Full, $policy->traceDetail(10));
        self::assertSame(Detail::Reduced, $policy->traceDetail(11));
        self::assertSame(Detail::Reduced, $policy->traceDetail(1000));
        self::assertSame(Detail::None, $policy->traceDetail(1001));
    }

    public function testUnbounded(): void
    {
        $policy = TieredReportingPolicy::unbounded();

        self::assertSame(Detail::Full, $policy->warningDetail(1));
        self::assertSame(Detail::Full, $policy->warningDetail(\PHP_INT_MAX));
        self::assertSame(Detail::Full, $policy->failureDetail(\PHP_INT_MAX));
        self::assertSame(Detail::Full, $policy->traceDetail(\PHP_INT_MAX));
    }

    public function testReduceTrace(): void
    {
        $trace = \implode("\n", \array_map(fn(int $frame) => "#$frame /src/File$frame.php(1): call()", \range(0, 14)));

        $reduced = TieredReportingPolicy::default()->reduceTrace($trace);
        self::assertSame(
            \implode(
                "\n",
                \array_map(fn(int $frame) => "#$frame /src/File$frame.php(1): call()", \range(0, 9))
            ) . "\n…",
            $reduced,
        );

        $policy = new TieredReportingPolicy([], [], [], reducedTraceLines: 2);
        self::assertSame(
            "#0 /src/File0.php(1): call()\n#1 /src/File1.php(1): call()\n…",
            $policy->reduceTrace($trace)
        );
        self::assertSame("#0 one\n#1 two", $policy->reduceTrace("#0 one\n#1 two"));
        self::assertSame('#0 one', $policy->reduceTrace('#0 one'));
    }

    public function testDescribeItem(): void
    {
        $policy = TieredReportingPolicy::default();
        self::assertSame('{"sku":"SKU-001"}', $policy->describeItem(['sku' => 'SKU-001']));
        self::assertSame('ArrayObject', $policy->describeItem(new ArrayObject()));
        self::assertSame(12, $policy->describeItem(12));

        $policy = new TieredReportingPolicy([], [], [], describeItem: fn(mixed $item) => \is_array(
            $item
        ) ? $item['sku'] : null);
        self::assertSame('SKU-001', $policy->describeItem(['sku' => 'SKU-001', 'name' => 'Product']));
        self::assertNull($policy->describeItem(new ArrayObject()));
    }

    public function testRankMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The rank of a threshold must be a positive integer, got "0".');

        new TieredReportingPolicy([0 => Detail::Full], [], []);
    }

    public function testRankMustBeAnInteger(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The rank of a threshold must be a positive integer, got "full".');

        new TieredReportingPolicy([], [], ['full' => Detail::Full]);
    }

    public function testDetailMustBeADetail(): void
    {
        $this->expectException(UnexpectedValueException::class);

        new TieredReportingPolicy([10 => 'full'], [], []);
    }

    public function testReducedTraceKeepsAtLeastOneLine(): void
    {
        $this->expectException(UnexpectedValueException::class);

        new TieredReportingPolicy([], [], [], reducedTraceLines: 0);
    }
}
