<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutor;

/**
 * Execute the {@see FailStaleJobExecutionsJob}: mark as failed the job executions left running by a process that died.
 */
#[AsCommand(
    name: 'yokai:batch:fail-stale',
    description: 'Mark as failed the job executions left running by a process that died.',
)]
final class FailStaleJobExecutionsCommand extends Command
{
    /**
     * @param string $jobName The name under which the {@see FailStaleJobExecutionsJob} is registered.
     */
    public function __construct(
        private readonly JobExecutionAccessor $jobExecutionAccessor,
        private readonly JobExecutor $jobExecutor,
        private readonly string $jobName = FailStaleJobExecutionsJob::JOB_NAME,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(
            <<<EOF
The <info>%command.name%</info> command marks as failed the job executions that are still running,
while their process has sent no sign of life for longer than the threshold of their job:

    <info>php %command.full_name%</info>

Run it periodically, with a crontab or a scheduler for instance.
EOF,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $execution = $this->jobExecutionAccessor->get($this->jobName, []);
        $this->jobExecutor->execute($execution);

        if ($execution->getStatus() !== BatchStatus::Completed) {
            $io->error(
                \array_merge(
                    ['The job executions left running could not be checked.'],
                    \array_map(fn($failure) => (string)$failure, $execution->getAllFailures()),
                ),
            );

            return self::FAILURE;
        }

        /** @var int $checked */
        $checked = $execution->getSummary()->get('checked');
        /** @var int $failed */
        $failed = $execution->getSummary()->get('failed');
        $io->success(\sprintf('%d silent job execution(s) checked, %d marked as failed.', $checked, $failed));

        return self::SUCCESS;
    }
}
