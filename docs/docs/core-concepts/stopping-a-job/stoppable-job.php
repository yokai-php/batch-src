<?php

declare(strict_types=1);

use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;

class NotifySubscribersJob implements JobInterface
{
    public function __construct(
        private JobExecutionTicker $ticker,
    ) {
    }

    public function execute(JobExecution $jobExecution): void
    {
        $this->openConnection();
        try {
            foreach ($this->subscribers() as $subscriber) {
                // notify the subscriber
                $jobExecution->getSummary()->increment('sent');

                // a safe point: each time it stores the job execution, the ticker checks for a stop request,
                // and throws a JobExecutionStoppedException if there is one
                $this->ticker->tick($jobExecution);
            }

            // every subscriber was notified: the job completes, even if a stop was requested meanwhile
            $this->ticker->tick($jobExecution, force: true, stoppable: false);
        } finally {
            // whether the job ends or stops
            $this->closeConnection();
        }
    }

    /**
     * @return iterable<string>
     */
    private function subscribers(): iterable
    {
        yield 'john@example.com';
        yield 'jane@example.com';
    }

    private function openConnection(): void
    {
    }

    private function closeConnection(): void
    {
    }
}
