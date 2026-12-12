<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Symfony\Console;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Bridge\Symfony\Console\StopJobCommand;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Storage\NullJobExecutionStorage;
use Yokai\Batch\Storage\StoppableJobExecutionStorageInterface;
use Yokai\Batch\Test\Clock\FrozenClock;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;

final class StopJobCommandTest extends TestCase
{
    private InMemoryJobExecutionStorage $storage;

    protected function setUp(): void
    {
        $this->storage = new InMemoryJobExecutionStorage(
            JobExecution::createRoot('pending', 'import', new NullJobExecutionLogger()),
            JobExecution::createRoot('running', 'import', new NullJobExecutionLogger(), BatchStatus::Running),
            JobExecution::createRoot('completed', 'import', new NullJobExecutionLogger(), BatchStatus::Completed),
        );
    }

    public function testStopsAPendingExecution(): void
    {
        $tester = $this->execute('pending');

        $tester->assertCommandIsSuccessful();
        self::assertSame(
            '[OK] The job execution was stopped: it had not started yet.',
            \trim($tester->getDisplay(true)),
        );
        self::assertSame(BatchStatus::Stopped, $this->storage->retrieve('import', 'pending')->getStatus());
    }

    public function testRequestsARunningExecutionToStop(): void
    {
        $tester = $this->execute('running');

        $tester->assertCommandIsSuccessful();
        self::assertSame(
            '[OK] The job execution was requested to stop: it stops at its next safe point.',
            \trim($tester->getDisplay(true)),
        );
        self::assertTrue($this->storage->isStopRequested('import', 'running'));
    }

    public function testCannotStopAnExecutionThatHasEnded(): void
    {
        $tester = $this->execute('completed');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString(
            'with the Completed status.',
            \preg_replace('/\s+/', ' ', $tester->getDisplay(true)),
        );
    }

    public function testUnknownExecution(): void
    {
        $tester = $this->execute('unknown');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString(
            'Job execution "unknown" of job "import" cannot be found',
            $tester->getDisplay(true),
        );
    }

    public function testStorageThatDoesNotKeepTheStopRequests(): void
    {
        $tester = new CommandTester(new StopJobCommand(new NullJobExecutionStorage(), null));
        $tester->execute(['job' => 'import', 'id' => 'running']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString(
            'The job execution storage does not support stopping a job execution.',
            $tester->getDisplay(true),
        );
    }

    public function testRequestCannotBeStored(): void
    {
        $storage = $this->createStub(StoppableJobExecutionStorageInterface::class);
        $storage->method('retrieve')
            ->willReturn(
                JobExecution::createRoot('running', 'import', new NullJobExecutionLogger(), BatchStatus::Running)
            );
        $storage->method('requestStop')
            ->willThrowException(new CannotStoreJobExecutionException('import', 'running'));
        $stopper = new JobExecutionStopper($storage, new FrozenClock(new DateTimeImmutable()));
        $tester = new CommandTester(new StopJobCommand($storage, $stopper));
        $tester->execute(['job' => 'import', 'id' => 'running']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString(
            'Cannot store job execution "running" of job "import"',
            $tester->getDisplay(true),
        );
    }

    private function execute(string $id): CommandTester
    {
        $stopper = new JobExecutionStopper($this->storage, new FrozenClock(new DateTimeImmutable()));
        $tester = new CommandTester(new StopJobCommand($this->storage, $stopper));
        $tester->execute(['job' => 'import', 'id' => $id]);

        return $tester;
    }
}
