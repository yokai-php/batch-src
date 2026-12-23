<?php

declare(strict_types=1);

namespace Yokai\Batch\Reporting;

use Yokai\Batch\Failure;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Warning;

/**
 * How much of a {@see Warning}, of a {@see Failure}, or of the trace of an exception, a {@see JobExecution} keeps.
 * Chosen by a {@see ReportingPolicyInterface}, from the rank of the warning, of the failure or of the exception.
 */
enum Detail: string
{
    /**
     * The warning keeps its context, every object or resource replaced by its description.
     * The failure is kept as is. The trace of the exception is kept whole.
     */
    case Full = 'full';

    /**
     * Every value of the warning context is a scalar: arrays, objects and resources are replaced by a short description.
     * The strings of the failure are truncated. The trace of the exception is shortened.
     */
    case Reduced = 'reduced';

    /**
     * The warning, or the failure, is counted, but not kept.
     * The trace of the exception is not kept.
     */
    case None = 'none';
}
