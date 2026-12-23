<?php

declare(strict_types=1);

namespace Yokai\Batch\Reporting;

use Yokai\Batch\Failure;
use Yokai\Batch\Job\Item\Exception\SkipItemCauseInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Warning;

/**
 * Decide how much a {@see JobExecution} keeps of each {@see Warning} and of each {@see Failure},
 * so that the memory they use stays bounded, whatever their number.
 */
interface ReportingPolicyInterface
{
    /**
     * Detail kept for the Nth warning of a job execution (starting at 1).
     */
    public function warningDetail(int $rank): Detail;

    /**
     * Detail kept for the Nth failure of a job execution (starting at 1), its trace included.
     */
    public function failureDetail(int $rank): Detail;

    /**
     * Detail kept for the trace of the Nth exception reported by an item skip (starting at 1).
     */
    public function traceDetail(int $rank): Detail;

    /**
     * Shorten the trace of an exception, when {@see ReportingPolicyInterface::traceDetail()}
     * or {@see ReportingPolicyInterface::failureDetail()} is {@see Detail::Reduced}.
     */
    public function reduceTrace(string $trace): string;

    /**
     * Scalar representation of a skipped item, kept in the warning instead of the item itself.
     * Used by every {@see SkipItemCauseInterface} of the library, through {@see JobExecution::describeSkippedItem()}.
     */
    public function describeItem(mixed $item): string|int|float|bool|null;
}
