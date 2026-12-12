<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Yokai\Batch\Bridge\Symfony\Console\FailStaleJobExecutionsCommand;
use Yokai\Batch\Bridge\Symfony\Console\RunJobCommand;
use Yokai\Batch\Bridge\Symfony\Console\SetupStorageCommand;
use Yokai\Batch\Bridge\Symfony\Console\StopJobCommand;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

return static function (ContainerConfigurator $container): void {
    $container->services()

        // Removed by ConfigureStoragePass when the storage cannot be queried
        ->set(FailStaleJobExecutionsCommand::class)
            ->args([
                service(JobExecutionAccessor::class),
                service(JobExecutor::class),
            ])
            ->tag('console.command')

        ->set(RunJobCommand::class)
            ->args([
                service(JobExecutionAccessor::class),
                service(JobExecutor::class),
            ])
            ->tag('console.command')

        ->set(SetupStorageCommand::class)
            ->args([
                service(JobExecutionStorageInterface::class),
            ])
            ->tag('console.command')

        ->set(StopJobCommand::class)
            ->args([
                service(JobExecutionStorageInterface::class),
                service(JobExecutionStopper::class)->nullOnInvalid(),
            ])
            ->tag('console.command')
    ;
};
