<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job;

use PHPUnit\Framework\TestCase;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Reporting\TieredReportingPolicy;
use Yokai\Batch\Test\Factory\SequenceJobExecutionIdGenerator;
use Yokai\Batch\Test\Storage\InMemoryJobExecutionStorage;

final class JobExecutionAccessorTest extends TestCase
{
    public function test(): void
    {
        $accessor = new JobExecutionAccessor(
            new JobExecutionFactory(
                new SequenceJobExecutionIdGenerator(['123', '456']),
                new NullJobExecutionParametersBuilder(),
                new InMemoryJobExecutionLoggerFactory(new SystemClock()),
                new SystemClock(),
            ),
            $storage = new InMemoryJobExecutionStorage(
                $existing = JobExecution::createRoot('abc', 'test', new NullJobExecutionLogger()),
            ),
        );

        self::assertSame($existing, $accessor->get('test', ['_id' => 'abc']));

        $new = $accessor->get('test', ['foo' => 'FOO']);
        self::assertSame('123', $new->getId());
        self::assertSame('FOO', $new->getParameter('foo'));
        self::assertSame($new, $storage->retrieve('test', '123'));

        self::assertSame($new, $accessor->get('test', ['_id' => '123']));
    }

    public function testStoredExecutionUsesTheReportingPolicyOfItsJob(): void
    {
        $accessor = new JobExecutionAccessor(
            new JobExecutionFactory(
                new SequenceJobExecutionIdGenerator(['123']),
                new NullJobExecutionParametersBuilder(),
                new InMemoryJobExecutionLoggerFactory(new SystemClock()),
                new SystemClock(),
                $default = new TieredReportingPolicy([], [], []),
                ['import' => $import = TieredReportingPolicy::unbounded()],
            ),
            new InMemoryJobExecutionStorage(
                // Stored by an asynchronous launcher, restored with the default reporting policy of the library
                JobExecution::createRoot('abc', 'import', new NullJobExecutionLogger()),
                JobExecution::createRoot('def', 'export', new NullJobExecutionLogger()),
            ),
        );

        self::assertSame($import, $accessor->get('import', ['_id' => 'abc'])->getReportingPolicy());
        self::assertSame($default, $accessor->get('export', ['_id' => 'def'])->getReportingPolicy());
        self::assertSame($import, $accessor->get('import', [])->getReportingPolicy());
    }
}
