<?php

declare(strict_types=1);

namespace Yokai\Batch\Reporting;

use Closure;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Exception\UnexpectedValueException;

/**
 * A {@see WarningPolicyInterface} with thresholds: the detail kept depends on the rank of the warning,
 * or of the exception for traces, and nothing is kept beyond the last threshold.
 *
 * With thresholds [100 => Detail::Full, 1000 => Detail::Reduced]:
 * warnings 1 to 100 are kept with their full context, warnings 101 to 1000 are reduced,
 * and the following ones are only counted.
 */
final readonly class TieredWarningPolicy implements WarningPolicyInterface
{
    /**
     * Thresholds of the warnings in {@see TieredWarningPolicy::default()}:
     * no warning is kept in full, the first 1,000 warnings are reduced, the following ones are only counted.
     */
    public const DEFAULT_WARNINGS = [1000 => Detail::Reduced];

    /**
     * Thresholds of the traces in {@see TieredWarningPolicy::default()}:
     * the first 10 traces are kept in full, the following ones are reduced up to the 1,000th, then not kept.
     */
    public const DEFAULT_TRACES = [10 => Detail::Full, 1000 => Detail::Reduced];

    /**
     * Upper rank (included) => detail, sorted by rank.
     * @var array<int, Detail>
     */
    private array $warnings;

    /**
     * Upper rank (included) => detail, sorted by rank.
     * @var array<int, Detail>
     */
    private array $traces;

    /**
     * @var (Closure(mixed): (string|int|float|bool|null))|null
     */
    private Closure|null $describeItem;

    /**
     * @param array<int, Detail> $warnings Upper rank (included) of each threshold => detail kept up to this rank,
     *                                     for instance [100 => Detail::Full, 1000 => Detail::Reduced].
     *                                     Beyond the last threshold, warnings are only counted.
     * @param array<int, Detail> $traces The same, for the traces of the exceptions reported by item skips.
     * @param int $reducedTraceLines Number of lines (frames) kept in a reduced trace.
     * @param (Closure(mixed): (string|int|float|bool|null))|null $describeItem Scalar representation of a skipped item,
     *                                     defaults to {@see ScalarRepresentation::of()}.
     */
    public function __construct(
        array $warnings,
        array $traces,
        private int $reducedTraceLines = 10,
        Closure|null $describeItem = null,
    ) {
        $this->warnings = self::thresholds($warnings);
        $this->traces = self::thresholds($traces);
        if ($reducedTraceLines < 1) {
            throw UnexpectedValueException::min(1, $reducedTraceLines);
        }
        $this->describeItem = $describeItem;
    }

    /**
     * The default policy: no warning is kept in full,
     * the first 1,000 warnings are reduced, and the following ones are only counted.
     * The first 10 traces are kept in full, the following ones are reduced up to the 1,000th, then not kept.
     */
    public static function default(): self
    {
        return new self(self::DEFAULT_WARNINGS, self::DEFAULT_TRACES);
    }

    /**
     * Keep every warning and every trace in full, close to what was kept before 1.0:
     * objects and resources of the context are still replaced by their representation.
     * The memory used by warnings is not bounded anymore: use it only for jobs with few warnings.
     */
    public static function unbounded(): self
    {
        return new self([\PHP_INT_MAX => Detail::Full], [\PHP_INT_MAX => Detail::Full]);
    }

    public function warningDetail(int $rank): Detail
    {
        return self::detail($this->warnings, $rank);
    }

    public function traceDetail(int $rank): Detail
    {
        return self::detail($this->traces, $rank);
    }

    public function reduceTrace(string $trace): string
    {
        $lines = \explode("\n", $trace, $this->reducedTraceLines + 1);
        if (\count($lines) <= $this->reducedTraceLines) {
            return $trace;
        }

        \array_pop($lines);
        $lines[] = '…';

        return \implode("\n", $lines);
    }

    public function describeItem(mixed $item): string|int|float|bool|null
    {
        if ($this->describeItem !== null) {
            return ($this->describeItem)($item);
        }

        return ScalarRepresentation::of($item);
    }

    /**
     * @param array<mixed> $thresholds
     *
     * @return array<int, Detail>
     */
    private static function thresholds(array $thresholds): array
    {
        foreach ($thresholds as $rank => $detail) {
            if (!\is_int($rank) || $rank < 1) {
                throw new InvalidArgumentException(
                    \sprintf('The rank of a threshold must be a positive integer, got "%s".', $rank),
                );
            }
            if (!$detail instanceof Detail) {
                throw UnexpectedValueException::type(Detail::class, $detail);
            }
        }

        /** @var array<int, Detail> $thresholds */
        \ksort($thresholds);

        return $thresholds;
    }

    /**
     * @param array<int, Detail> $thresholds
     */
    private static function detail(array $thresholds, int $rank): Detail
    {
        foreach ($thresholds as $upperRank => $detail) {
            if ($rank <= $upperRank) {
                return $detail;
            }
        }

        return Detail::None;
    }
}
