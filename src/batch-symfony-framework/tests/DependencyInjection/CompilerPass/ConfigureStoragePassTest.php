<?php

declare(strict_types=1);

namespace DependencyInjection\CompilerPass;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Yokai\Batch\Bridge\Symfony\Console\FailStaleJobExecutionsCommand;
use Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection\CompilerPass\ConfigureStoragePass;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\ListableJobExecutionStorageInterface;
use Yokai\Batch\Storage\NullJobExecutionStorage;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;

final class ConfigureStoragePassTest extends TestCase
{
    public function testNominal(): void
    {
        $container = $this->process(function (ContainerBuilder $container) {
            $container->register('yokai_batch.storage.filesystem', FilesystemJobExecutionStorage::class);
            $container->setAlias(JobExecutionStorageInterface::class, 'yokai_batch.storage.filesystem');
            $container->register(JobExecutionStopper::class);
            $container->register(FailStaleJobExecutionsJob::class);
            $container->register(FailStaleJobExecutionsCommand::class);
        });

        self::assertTrue($container->hasAlias(ListableJobExecutionStorageInterface::class));
        self::assertTrue($container->hasAlias(QueryableJobExecutionStorageInterface::class));
        self::assertTrue($container->hasAlias(StoppableJobExecutionStorageInterface::class));
        self::assertTrue($container->hasDefinition(JobExecutionStopper::class));
        self::assertTrue($container->hasDefinition(FailStaleJobExecutionsJob::class));
        self::assertTrue($container->hasDefinition(FailStaleJobExecutionsCommand::class));
    }

    public function testStorageThatCannotBeQueried(): void
    {
        $container = $this->process(function (ContainerBuilder $container) {
            $container->register('app.yokai_batch_storage', NullJobExecutionStorage::class);
            $container->setAlias(JobExecutionStorageInterface::class, 'app.yokai_batch_storage');
            $container->register(FailStaleJobExecutionsJob::class);
            $container->register(FailStaleJobExecutionsCommand::class);
        });

        self::assertFalse($container->hasAlias(QueryableJobExecutionStorageInterface::class));
        self::assertFalse($container->hasDefinition(FailStaleJobExecutionsJob::class));
        self::assertFalse($container->hasDefinition(FailStaleJobExecutionsCommand::class));
    }

    public function testStorageThatDoesNotKeepTheStopRequests(): void
    {
        $container = $this->process(function (ContainerBuilder $container) {
            $container->register('app.yokai_batch_storage', NullJobExecutionStorage::class);
            $container->setAlias(JobExecutionStorageInterface::class, 'app.yokai_batch_storage');
            $container->register(JobExecutionStopper::class);
        });

        self::assertFalse($container->hasAlias(StoppableJobExecutionStorageInterface::class));
        self::assertFalse($container->hasDefinition(JobExecutionStopper::class));
    }

    public function testMissingService(): void
    {
        $this->expectExceptionObject(
            new LogicException('Job execution storage service "app.yokai_batch_storage" does not exists.'),
        );
        $this->process(function (ContainerBuilder $container) {
            $container->setAlias(JobExecutionStorageInterface::class, 'app.yokai_batch_storage');
        });
    }

    public function testInvalidService(): void
    {
        $this->expectExceptionObject(
            new LogicException(
                'Job execution storage service "app.yokai_batch_storage" must implements interface "' . JobExecutionStorageInterface::class . '".',
            ),
        );
        $this->process(function (ContainerBuilder $container) {
            $container->register('app.yokai_batch_storage', self::class);
            $container->setAlias(JobExecutionStorageInterface::class, 'app.yokai_batch_storage');
        });
    }

    private function process(\Closure $configure): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $configure($container);
        (new ConfigureStoragePass())->process($container);

        return $container;
    }
}
