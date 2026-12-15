<?php

declare(strict_types=1);

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Yokai\Batch\Event\PostWriteEvent;
use Yokai\Batch\Event\PreWriteEvent;

final class MeasureWriteDuration
{
    private float $startedAt = 0.0;

    #[AsEventListener]
    public function onPreWrite(PreWriteEvent $event): void
    {
        $this->startedAt = microtime(true);
    }

    #[AsEventListener]
    public function onPostWrite(PostWriteEvent $event): void
    {
        // The summary is stored with the job execution: the total is available there.
        $event->getExecution()->getSummary()->increment('write_seconds', microtime(true) - $this->startedAt);
    }
}
