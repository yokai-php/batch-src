<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Symfony\Console;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Bridge\Symfony\Console\FailStaleJobExecutionsCommand;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;

final class FailStaleJobExecutionsCommandTest extends TestCase
{
    private FrozenClock $clock;
    private InMemoryJobExecutionStorage $storage;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-12 12:00:00+00:00'));
        $this->storage = new InMemoryJobExecutionStorage();
    }

    public function testFailsTheStaleJobExecutions(): void
    {
        $stale = JobExecution::createRoot('stale', 'import', new NullJobExecutionLogger(), BatchStatus::Running);
        $stale->setStartTime(new DateTimeImmutable('2026-12-12 10:00:00+00:00'));
        $alive = JobExecution::createRoot('alive', 'import', new NullJobExecutionLogger(), BatchStatus::Running);
        $alive->setStartTime(new DateTimeImmutable('2026-12-12 10:00:00+00:00'));
        $alive->setHeartbeatAt(new DateTimeImmutable('2026-12-12 11:59:00+00:00'));
        $this->storage->store($stale);
        $this->storage->store($alive);

        $tester = $this->execute(new FailStaleJobExecutionsJob($this->storage, $this->clock));

        $tester->assertCommandIsSuccessful();
        self::assertSame(
            '[OK] 1 silent job execution(s) checked, 1 marked as failed.',
            \trim($tester->getDisplay(true)),
        );
        self::assertSame(BatchStatus::Failed, $stale->getStatus());
        self::assertSame(BatchStatus::Running, $alive->getStatus());
        $executions = $this->storage->list(FailStaleJobExecutionsJob::JOB_NAME);
        self::assertCount(1, \iterator_to_array($executions), 'The execution of the job is stored');
    }

    public function testFailsWhenTheJobFails(): void
    {
        $job = $this->createStub(JobInterface::class);
        $job->method('execute')->willThrowException(new \RuntimeException('The storage is down'));

        $tester = $this->execute($job);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $display = \trim($tester->getDisplay(true));
        self::assertStringContainsString('[ERROR] The job executions left running could not be checked.', $display);
        self::assertStringContainsString('The storage is down', $display);
    }

    private function execute(JobInterface $job): CommandTester
    {
        $command = new FailStaleJobExecutionsCommand(
            new JobExecutionAccessor(
                new JobExecutionFactory(
                    new UniqidJobExecutionIdGenerator(),
                    new NullJobExecutionParametersBuilder(),
                    new NullJobExecutionLoggerFactory(),
                    $this->clock,
                ),
                $this->storage,
            ),
            new JobExecutor(
                JobRegistry::fromJobArray([FailStaleJobExecutionsJob::JOB_NAME => $job]),
                $this->storage,
                null,
                $this->clock,
            ),
        );
        $tester = new CommandTester($command);
        $tester->execute([]);

        return $tester;
    }
}
