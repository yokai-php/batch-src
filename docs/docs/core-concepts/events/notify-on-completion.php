<?php

declare(strict_types=1);

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Yokai\Batch\Event\PostExecuteEvent;

interface Notifier
{
    public function notify(string $message): void;
}

#[AsEventListener]
final class NotifyWhenImportIsOver
{
    public function __construct(
        private Notifier $notifier,
    ) {
    }

    public function __invoke(PostExecuteEvent $event): void
    {
        $execution = $event->getExecution();

        // Child executions of a job with children also trigger this event.
        if ($execution->getParentExecution() !== null || $execution->getJobName() !== 'import') {
            return;
        }

        $this->notifier->notify(sprintf(
            'Import %s finished with status "%s" in %s, with %d warning(s).',
            $execution->getId(),
            $execution->getStatus()->name,
            $execution->getDuration()?->format('%Hh %Im %Ss'),
            count($execution->getAllWarnings()),
        ));
    }
}
