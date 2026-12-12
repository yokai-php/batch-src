<?php

declare(strict_types=1);

namespace Yokai\Batch\Reporting;

use Yokai\Batch\JobExecution;
use Yokai\Batch\Warning;

/**
 * How much of a {@see Warning}, or of the trace of an exception, a {@see JobExecution} keeps.
 * Chosen by a {@see WarningPolicyInterface}, from the rank of the warning or of the exception.
 */
enum Detail: string
{
    /**
     * The warning keeps its context, every object or resource replaced by its description.
     * The trace of the exception is kept whole.
     */
    case Full = 'full';

    /**
     * Every value of the warning context is a scalar: arrays, objects and resources are replaced by a short description.
     * The trace of the exception is shortened.
     */
    case Reduced = 'reduced';

    /**
     * The warning is counted, but not kept.
     * The trace of the exception is not kept.
     */
    case None = 'none';
}
