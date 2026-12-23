<?php

declare(strict_types=1);

namespace Yokai\Batch\Job\Item\Exception;

use Throwable;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Warning;

/**
 * Skip item when an exception occurs and leave a warning with exception to the {@see JobExecution}.
 */
final readonly class SkipItemOnError implements SkipItemCauseInterface
{
    public function __construct(
        private Throwable $error,
    ) {
    }

    /**
     * The trace of the exception is kept as the reporting policy decides from the number of items errored so far:
     * whole, reduced, or not at all. It is not computed when the warning is only counted.
     */
    public function report(JobExecution $execution, int|string $index, mixed $item): void
    {
        $summary = $execution->getSummary();
        $summary->increment('errored');

        $context = $execution->describeSkippedItem($index, $item) + [
            'class' => $this->error::class,
            'message' => $this->error->getMessage(),
            'code' => $this->error->getCode(),
        ];

        $policy = $execution->getReportingPolicy();
        if ($policy->warningDetail($execution->countWarnings() + 1) !== Detail::None) {
            $rank = $summary->get('errored');
            $trace = match ($policy->traceDetail(\is_int($rank) ? $rank : 1)) {
                Detail::Full => $this->error->getTraceAsString(),
                Detail::Reduced => $policy->reduceTrace($this->error->getTraceAsString()),
                Detail::None => null,
            };
            if ($trace !== null) {
                $context['trace'] = $trace;
            }
        }

        $execution->addWarning(new Warning('An error occurred.', [], $context));
    }

    public function getError(): Throwable
    {
        return $this->error;
    }
}
