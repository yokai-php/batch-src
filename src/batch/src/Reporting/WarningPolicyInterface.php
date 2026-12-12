<?php

declare(strict_types=1);

namespace Yokai\Batch\Reporting;

use Yokai\Batch\Job\Item\Exception\SkipItemCauseInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Warning;

/**
 * Decide how much a {@see JobExecution} keeps of each {@see Warning},
 * so that the memory used by warnings stays bounded, whatever the number of warnings.
 */
interface WarningPolicyInterface
{
    /**
     * Detail kept for the Nth warning of a job execution (starting at 1).
     */
    public function warningDetail(int $rank): Detail;

    /**
     * Detail kept for the trace of the Nth exception reported by an item skip (starting at 1).
     */
    public function traceDetail(int $rank): Detail;

    /**
     * Shorten the trace of an exception, when {@see WarningPolicyInterface::traceDetail()} is {@see Detail::Reduced}.
     */
    public function reduceTrace(string $trace): string;

    /**
     * Scalar representation of a skipped item, kept in the warning instead of the item itself.
     * Used by every {@see SkipItemCauseInterface} of the library, through {@see JobExecution::describeSkippedItem()}.
     */
    public function describeItem(mixed $item): string|int|float|bool|null;
}
