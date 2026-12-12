<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\FileJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Launcher\SimpleJobLauncher;
use Yokai\Batch\Logger\File\FileJobExecutionLogger;
use Yokai\Batch\Logger\File\LogDirectory;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Tests\Bridge\Doctrine\DBAL\Dummy\SingleConnectionRegistry;

/**
 * An application stores job execution logs in memory, then switches to log files:
 * job executions stored before the switch keep their logs readable.
 */
final class SwitchLoggingFromMemoryToFilesTest extends TestCase
{
    private const LOGS_DIR = ARTIFACT_DIR . '/switch-logging-logs';
    private const STORAGE_DIR = ARTIFACT_DIR . '/switch-logging-storage';

    protected function setUp(): void
    {
        (new Filesystem())->remove([self::LOGS_DIR, self::STORAGE_DIR]);
    }

    /**
     * @param \Closure(JobExecutionLoggerFactoryInterface): QueryableJobExecutionStorageInterface $createStorage
     */
    #[DataProvider('storages')]
    public function testSwitch(\Closure $createStorage): void
    {
        $clock = new SystemClock();

        $memory = new InMemoryJobExecutionLoggerFactory($clock);
        $before = $this->launcher($memory, $createStorage($memory))->launch('logging');

        $file = new FileJobExecutionLoggerFactory(new LogDirectory(self::LOGS_DIR), $clock);
        $storage = $createStorage($file);
        $after = $this->launcher($file, $storage)->launch('logging');

        $before = $storage->retrieve('logging', $before->getId());
        self::assertInstanceOf(InMemoryJobExecutionLogger::class, $before->getLogger());
        self::assertStringContainsString('Job is running', $before->getLogger()->getLogsContent());

        $after = $storage->retrieve('logging', $after->getId());
        self::assertInstanceOf(FileJobExecutionLogger::class, $after->getLogger());
        self::assertStringContainsString('Job is running', $after->getLogger()->getLogsContent());
        self::assertFileExists(self::LOGS_DIR . '/' . $after->getId() . '.log');

        $storage->remove($before);
        $storage->remove($after);
        self::assertSame([], \glob(self::LOGS_DIR . '/*'));
    }

    public static function storages(): \Generator
    {
        yield 'Filesystem' => [
            fn(JobExecutionLoggerFactoryInterface $loggerFactory) => new FilesystemJobExecutionStorage(
                new JsonJobExecutionSerializer($loggerFactory),
                $loggerFactory,
                self::STORAGE_DIR,
            ),
        ];

        $connection = null;
        yield 'Doctrine DBAL' => [
            function (JobExecutionLoggerFactoryInterface $loggerFactory) use (&$connection) {
                // the same database before and after the switch
                $connection ??= DriverManager::getConnection(
                    (new DsnParser())->parse((string)\getenv('DATABASE_URL')),
                );
                $storage = new DoctrineDBALJobExecutionStorage(
                    new SingleConnectionRegistry($connection),
                    $loggerFactory,
                    [],
                );
                $storage->setup();

                return $storage;
            },
        ];
    }

    private function launcher(
        JobExecutionLoggerFactoryInterface $loggerFactory,
        QueryableJobExecutionStorageInterface $storage,
    ): SimpleJobLauncher {
        $clock = new SystemClock();
        $job = new class implements JobInterface {
            public function execute(JobExecution $jobExecution): void
            {
                $jobExecution->getLogger()->info('Job is running');
            }
        };

        return new SimpleJobLauncher(
            new JobExecutionAccessor(
                new JobExecutionFactory(
                    new UniqidJobExecutionIdGenerator(),
                    new NullJobExecutionParametersBuilder(),
                    $loggerFactory,
                    $clock,
                ),
                $storage,
            ),
            new JobExecutor(JobRegistry::fromJobArray(['logging' => $job]), $storage, null, $clock),
        );
    }
}
