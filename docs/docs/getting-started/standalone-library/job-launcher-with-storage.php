<?php

declare(strict_types=1);

use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Launcher\SimpleJobLauncher;
use Yokai\Batch\Registry\JobContainer;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;

$container = new JobContainer([
    'import' => new class implements JobInterface {
        public function execute(JobExecution $jobExecution): void
        {
            $fileToImport = $jobExecution->getParameter('path');
            // your import logic here
        }
    },
]);

$clock = new SystemClock(); // or any implementation of \Psr\Clock\ClockInterface
$loggerFactory = new InMemoryJobExecutionLoggerFactory($clock);
$jobExecutionStorage = new FilesystemJobExecutionStorage(
    new JsonJobExecutionSerializer($loggerFactory),
    $loggerFactory,
    '/dir/where/jobs/are/stored',
);
$launcher = new SimpleJobLauncher(
    new JobExecutionAccessor(
        new JobExecutionFactory(
            new UniqidJobExecutionIdGenerator(),
            new NullJobExecutionParametersBuilder(),
            $loggerFactory,
            $clock,
        ),
        $jobExecutionStorage
    ),
    new JobExecutor(
        new JobRegistry($container),
        $jobExecutionStorage,
        null, // or an instance of \Psr\EventDispatcher\EventDispatcherInterface
        $clock,
    )
);

$importExecution = $launcher->launch('import', ['path' => '/path/to/file/to/import']);
