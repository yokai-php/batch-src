<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage;
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\FileJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Launcher\SimpleJobLauncher;
use Yokai\Batch\Logger\File\LogDirectory;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\Tests\Bridge\Doctrine\DBAL\Dummy\SingleConnectionRegistry;

final class PurgeJobExecutionsWithLogFilesTest extends TestCase
{
    private const LOGS_DIR = ARTIFACT_DIR . '/purge-logs';
    private const STORAGE_DIR = ARTIFACT_DIR . '/purge-storage';

    protected function setUp(): void
    {
        (new Filesystem())->remove([self::LOGS_DIR, self::STORAGE_DIR]);
    }

    /**
     * @param \Closure(ClockInterface): JobExecutionLoggerFactoryInterface                       $createLoggerFactory
     * @param \Closure(JobExecutionLoggerFactoryInterface): QueryableJobExecutionStorageInterface $createStorage
     */
    #[DataProvider('loggerFactoriesAndStorages')]
    public function testPurgeDeletesLogFiles(\Closure $createLoggerFactory, \Closure $createStorage): void
    {
        $clock = new SystemClock();
        $loggerFactory = $createLoggerFactory($clock);
        $storage = $createStorage($loggerFactory);
        $job = new class implements JobInterface {
            public function execute(JobExecution $jobExecution): void
            {
                $jobExecution->getLogger()->info('Job is running');
            }
        };
        $launcher = new SimpleJobLauncher(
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

        $launcher->launch('logging');
        $launcher->launch('logging');
        self::assertCount(2, self::logFiles());

        $storage->purge((new QueryBuilder())->jobs(['logging'])->getQuery());

        self::assertSame(0, $storage->count((new QueryBuilder())->getQuery()));
        self::assertSame([], self::logFiles());
    }

    public static function loggerFactoriesAndStorages(): \Generator
    {
        $loggerFactories = [
            'File' => fn(ClockInterface $clock) => new FileJobExecutionLoggerFactory(
                new LogDirectory(self::LOGS_DIR, 2),
                $clock,
            ),
            'Monolog stream' => fn(ClockInterface $clock) => new StreamJobExecutionLoggerFactory(
                new LogDirectory(self::LOGS_DIR, 2),
                $clock,
            ),
        ];
        foreach ($loggerFactories as $loggerFactoryName => $createLoggerFactory) {
            foreach (self::storages() as $storageName => [$createStorage]) {
                yield "{$loggerFactoryName} logs, {$storageName} storage" => [$createLoggerFactory, $createStorage];
            }
        }
    }

    private static function storages(): \Generator
    {
        yield 'Filesystem' => [
            fn(JobExecutionLoggerFactoryInterface $loggerFactory) => new FilesystemJobExecutionStorage(
                new JsonJobExecutionSerializer($loggerFactory),
                $loggerFactory,
                self::STORAGE_DIR,
            ),
        ];
        yield 'Doctrine DBAL' => [
            function (JobExecutionLoggerFactoryInterface $loggerFactory) {
                $connection = DriverManager::getConnection((new DsnParser())->parse((string)\getenv('DATABASE_URL')));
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

    /**
     * @return list<string>
     */
    private static function logFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            self::LOGS_DIR,
            \FilesystemIterator::SKIP_DOTS,
        ));
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $files[] = $file->getPathname();
        }

        return $files;
    }
}
