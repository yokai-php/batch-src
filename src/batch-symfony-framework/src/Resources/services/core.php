<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection\CompilerPass\ConfigureClockPass;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionIdGeneratorInterface;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\ChainJobExecutionParametersBuilder;
use Yokai\Batch\Factory\JobExecutionParametersBuilderInterface;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

return static function (ContainerConfigurator $container): void {
    $container->services()

        ->set(JobRegistry::class)

        ->set(JsonJobExecutionSerializer::class)
            ->args([
                service(JobExecutionLoggerFactoryInterface::class),
            ])

        ->set(JobExecutionFactory::class)
            ->args([
                service(JobExecutionIdGeneratorInterface::class),
                service(JobExecutionParametersBuilderInterface::class),
                service(JobExecutionLoggerFactoryInterface::class),
                service(ConfigureClockPass::CLOCK),
            ])

        ->set(JobExecutionAccessor::class)
            ->args([
                service(JobExecutionFactory::class),
                service(JobExecutionStorageInterface::class),
            ])

        ->set(JobExecutionTicker::class)
            ->args([
                service(JobExecutionStorageInterface::class),
                service(ConfigureClockPass::CLOCK),
            ])

        // Removed by ConfigureStoragePass when the storage does not keep the stop requests
        ->set(JobExecutionStopper::class)
            ->args([
                service(StoppableJobExecutionStorageInterface::class),
                service(ConfigureClockPass::CLOCK),
            ])

        // Removed by ConfigureStoragePass when the storage cannot be queried
        ->set(FailStaleJobExecutionsJob::class)
            ->args([
                service(QueryableJobExecutionStorageInterface::class),
                service(ConfigureClockPass::CLOCK),
            ])
            ->tag('yokai_batch.job', ['job' => FailStaleJobExecutionsJob::JOB_NAME])

        ->set(JobExecutor::class)
            ->args([
                service(JobRegistry::class),
                service(JobExecutionStorageInterface::class),
                service(EventDispatcherInterface::class)->nullOnInvalid(),
                service(ConfigureClockPass::CLOCK),
            ])

        ->set(JobExecutionParametersBuilderInterface::class, ChainJobExecutionParametersBuilder::class)
            ->args([
                tagged_iterator('yokai_batch.job_execution_parameters_builder'),
            ])
    ;
};
