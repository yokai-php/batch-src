<?php

declare(strict_types=1);

use Yokai\Batch\BatchStatus;
use Yokai\Batch\Event\ExceptionEvent;

final class ImportAbortedException extends RuntimeException
{
}

final class StopOnAbortListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        // The exception is still recorded as a failure of the job execution,
        // only the final status changes.
        if ($event->getException() instanceof ImportAbortedException) {
            $event->setStatus(BatchStatus::Stopped);
        }
    }
}
