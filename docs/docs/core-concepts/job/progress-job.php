<?php

declare(strict_types=1);

use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;

class SendNewslettersJob implements JobInterface
{
    public function __construct(
        private JobExecutionTicker $ticker,
    ) {
    }

    public function execute(JobExecution $jobExecution): void
    {
        foreach ($this->subscribers() as $subscriber) {
            // send the newsletter to the subscriber
            $jobExecution->getSummary()->increment('sent');

            // stores the job execution if the interval has elapsed since it was last stored
            $this->ticker->tick($jobExecution);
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
}
