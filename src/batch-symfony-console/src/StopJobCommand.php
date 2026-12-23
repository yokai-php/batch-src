<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\CannotStopJobExecutionException;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

/**
 * Stop a job execution, or request it to stop if it is running, see {@see JobExecutionStopper}.
 */
#[AsCommand(name: 'yokai:batch:stop', description: 'Stop a job execution, or request it to stop if it is running.')]
final class StopJobCommand extends Command
{
    /**
     * @param JobExecutionStopper|null $stopper Null when the storage does not keep the stop requests
     *                                          ({@see StoppableJobExecutionStorageInterface}).
     */
    public function __construct(
        private readonly JobExecutionStorageInterface $storage,
        private readonly JobExecutionStopper|null $stopper,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('job', InputArgument::REQUIRED, 'The name of the job');
        $this->addArgument('id', InputArgument::REQUIRED, 'The id of the job execution');
        $this->addUsage('import 6e2b4c5d8a1f3');
        $this->setHelp(
            <<<EOF
The <info>%command.name%</info> command stops a job execution that has not started yet,
or requests a job execution that is running to stop:

    <info>php %command.full_name% import 6e2b4c5d8a1f3</info>

A job execution that is running stops at its next safe point, between two batches for an item job.
A job that never checks for a stop request runs until its end.
EOF,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var string $jobName */
        $jobName = $input->getArgument('job');
        /** @var string $id */
        $id = $input->getArgument('id');

        if ($this->stopper === null) {
            $io->error('The job execution storage does not support stopping a job execution.');

            return self::FAILURE;
        }

        try {
            $execution = $this->storage->retrieve($jobName, $id);
            $this->stopper->stop($execution);
        } catch (
            JobExecutionNotFoundException|CannotStopJobExecutionException|CannotStoreJobExecutionException $exception
        ) {
            $io->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($execution->getStatus() === BatchStatus::Stopped) {
            $io->success('The job execution was stopped: it had not started yet.');
        } else {
            $io->success('The job execution was requested to stop: it stops at its next safe point.');
        }

        return self::SUCCESS;
    }
}
