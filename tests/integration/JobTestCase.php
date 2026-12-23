<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Failure;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Launcher\SimpleJobLauncher;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Warning;

abstract class JobTestCase extends TestCase
{
    private const ARTIFACTS_DIR = ARTIFACT_DIR;
    protected const STORAGE_DIR = self::ARTIFACTS_DIR . '/storage';
    protected const OUTPUT_DIR = self::ARTIFACTS_DIR . '/output';

    private static bool $run = false;

    public static function setUpBeforeClass(): void
    {
        if (!self::$run) {
            self::$run = true;

            if (\is_dir(self::ARTIFACTS_DIR)) {
                @\rmdir(self::ARTIFACTS_DIR);
                @\mkdir(self::STORAGE_DIR, 0755, true);
                @\mkdir(self::OUTPUT_DIR, 0755, true);
            }
        }
    }

    #[DataProvider('variant')]
    public function testExecuteJob(JobExecutionStorageInterface $jobExecutionStorage): void
    {
        $job = $this->createJob($jobExecutionStorage);
        $jobName = $this->getJobName();

        $launcher = new SimpleJobLauncher(
            new JobExecutionAccessor(
                new JobExecutionFactory(
                    new UniqidJobExecutionIdGenerator(),
                    new NullJobExecutionParametersBuilder(),
                    new InMemoryJobExecutionLoggerFactory(new SystemClock()),
                    new SystemClock(),
                ),
                $jobExecutionStorage,
            ),
            self::createJobExecutor($jobExecutionStorage, [$jobName => $job]),
        );

        $jobExecution = $launcher->launch($jobName);

        $this->assertAgainstExecution($jobExecutionStorage, $jobExecution);
    }

    public static function variant(): \Iterator
    {
        foreach (self::storages() as $storage) {
            yield [$storage];
        }
    }

    protected static function createJobExecutor(JobExecutionStorageInterface $storage, array $jobs): JobExecutor
    {
        return new JobExecutor(JobRegistry::fromJobArray($jobs), $storage, null, new SystemClock());
    }

    protected static function ticker(JobExecutionStorageInterface $storage): JobExecutionTicker
    {
        return new JobExecutionTicker($storage, new SystemClock());
    }

    abstract protected function createJob(JobExecutionStorageInterface $executionStorage): JobInterface;

    abstract protected function getJobName(): string;

    protected function assertAgainstExecution(
        JobExecutionStorageInterface $jobExecutionStorage,
        JobExecution $jobExecution,
    ): void {
        $this->compareExecutions(
            $jobExecution,
            $jobExecutionStorage->retrieve($jobExecution->getJobName(), $jobExecution->getId()),
        );
    }

    private function compareExecutions(JobExecution $jobExecution, JobExecution $storedJobExecution): void
    {
        self::assertSame($jobExecution->getId(), $storedJobExecution->getId());
        self::assertSame($jobExecution->getJobName(), $storedJobExecution->getJobName());
        self::compareStatuses($jobExecution->getStatus(), $storedJobExecution->getStatus());
        self::assertSame(
            \iterator_to_array($jobExecution->getParameters()),
            \iterator_to_array($storedJobExecution->getParameters()),
        );
        self::assertSame(
            \iterator_to_array($jobExecution->getSummary()),
            \iterator_to_array($storedJobExecution->getSummary()),
        );
        self::compareDates($jobExecution->getStartTime(), $storedJobExecution->getStartTime());
        self::compareDates($jobExecution->getEndTime(), $storedJobExecution->getEndTime());

        self::compareFailures($jobExecution->getFailures(), $storedJobExecution->getFailures());
        self::compareWarnings($jobExecution->getWarnings(), $storedJobExecution->getWarnings());

        foreach ($jobExecution->getChildExecutions() as $childExecution) {
            $this->compareExecutions(
                $childExecution,
                $storedJobExecution->getChildExecution($childExecution->getJobName()),
            );
        }
    }

    private static function storages(): \Iterator
    {
        yield new FilesystemJobExecutionStorage(
            new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock())),
            new InMemoryJobExecutionLoggerFactory(new SystemClock()),
            self::STORAGE_DIR,
        );
    }

    private static function compareStatuses(BatchStatus $expected, BatchStatus $actual): void
    {
        self::assertSame($expected, $actual);
    }

    private static function compareDates(\DateTimeInterface|null $expected, \DateTimeInterface|null $actual): void
    {
        self::assertSame(
            $expected?->format(\DateTime::ATOM) ?? null,
            $actual?->format(\DateTime::ATOM) ?? null,
        );
    }

    /**
     * @param Failure[] $expected
     * @param Failure[] $actual
     */
    private static function compareFailures(array $expected, array $actual): void
    {
        self::assertCount(\count($expected), $actual);

        foreach ($expected as $idx => $expectedFailure) {
            $actualFailure = $actual[$idx] ?? null;
            self::assertInstanceOf(Failure::class, $actualFailure);
            self::assertSame($expectedFailure->getClass(), $actualFailure->getClass());
            self::assertSame($expectedFailure->getMessage(), $actualFailure->getMessage());
            self::assertSame($expectedFailure->getCode(), $actualFailure->getCode());
            self::assertSame($expectedFailure->getParameters(), $actualFailure->getParameters());
            self::assertSame($expectedFailure->getTrace(), $actualFailure->getTrace());
        }
    }

    /**
     * @param Warning[] $expected
     * @param Warning[] $actual
     */
    private static function compareWarnings(array $expected, array $actual): void
    {
        self::assertCount(\count($expected), $actual);

        foreach ($expected as $idx => $expectedWarning) {
            $actualWarning = $actual[$idx] ?? null;
            self::assertInstanceOf(Warning::class, $actualWarning);
            self::assertSame($expectedWarning->getMessage(), $actualWarning->getMessage());
            self::assertSame($expectedWarning->getParameters(), $actualWarning->getParameters());
        }
    }
}
