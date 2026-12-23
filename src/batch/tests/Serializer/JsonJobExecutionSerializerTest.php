<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Serializer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\RuntimeException;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Failure;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\TieredReportingPolicy;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Warning;

final class JsonJobExecutionSerializerTest extends TestCase
{
    #[DataProvider('sets')]
    public function testSerialize(JobExecution $jobExecutionToSerialize, string $expectedSerializedJobExecution): void
    {
        $serializer = new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock()));
        self::assertSame($expectedSerializedJobExecution, $serializer->serialize($jobExecutionToSerialize));
    }

    #[DataProvider('sets')]
    public function testDenormalize(JobExecution $expectedjobExecution, string $serializedJobExecution): void
    {
        $serializer = new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock()));
        self::assertEquals(
            $expectedjobExecution,
            $serializer->unserialize($serializedJobExecution),
        );
    }

    public static function sets(): \Generator
    {
        yield [
            require __DIR__ . '/fixtures/minimal.object.php',
            \json_encode(require __DIR__ . '/fixtures/minimal.array.php'),
        ];
        yield [
            require __DIR__ . '/fixtures/fulfilled.object.php',
            \json_encode(require __DIR__ . '/fixtures/fulfilled.array.php'),
        ];
    }

    public function testWhatWasOnlyCountedRemainsCounted(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123',
            'test',
            new NullJobExecutionLogger(),
            reportingPolicy: new TieredReportingPolicy([1 => Detail::Full], [1 => Detail::Full], []),
        );
        $jobExecution->addChildExecution($child = $jobExecution->createChildExecution('child'));
        $jobExecution->addWarning(new Warning('Kept', [], ['itemIndex' => 1, 'row' => ['a', 'b']]));
        $jobExecution->addWarning(new Warning('Counted'));
        $child->addWarning(new Warning('Kept in child'));
        $jobExecution->addFailure(new Failure('Exception', 'Kept', 1, [], '#0 trace'));
        $jobExecution->addFailure(new Failure('Exception', 'Counted', 2));

        $serializer = new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock()));
        $restored = $serializer->unserialize($serializer->serialize($jobExecution));

        self::assertSame(2, $restored->countWarnings());
        self::assertSame(3, $restored->countAllWarnings());
        self::assertEquals($jobExecution->getWarnings(), $restored->getWarnings());
        self::assertEquals($child->getWarnings(), $restored->getChildExecution('child')?->getWarnings());
        self::assertSame(1, $restored->getWarnings()[0]->getItemIndex());
        self::assertSame(2, $restored->countFailures());
        self::assertEquals($jobExecution->getFailures(), $restored->getFailures());
        // What is restored is not logged
        self::assertSame('', $restored->getLogger()->getLogsContent());
    }

    #[DataProvider('invalidJobExecutions')]
    public function testSerializeThrowExceptionOnFailure(JobExecution $jobExecutionToSerialize): void
    {
        $this->expectException(RuntimeException::class);

        $serializer = new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock()));
        $serializer->serialize($jobExecutionToSerialize);
    }

    public static function invalidJobExecutions(): \Generator
    {
        $jobExecutionWithResource = JobExecution::createRoot('123', 'test', new NullJobExecutionLogger());
        $jobExecutionWithResource->getSummary()->set('fail', \fopen(__FILE__, 'r'));
        yield [$jobExecutionWithResource];
    }

    #[DataProvider('invalidJSON')]
    public function testUnSerializeThrowExceptionOnFailure(string $json): void
    {
        $this->expectException(RuntimeException::class);

        $serializer = new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock()));
        $serializer->unserialize($json);
    }

    public static function invalidJSON(): \Generator
    {
        yield ['malformed JSON'];
        yield ['"json string"'];

        $minimal = require __DIR__ . '/fixtures/minimal.array.php';
        yield [\json_encode(\array_merge($minimal, ['startTime' => 'not a date']))];
        yield [\json_encode(\array_merge($minimal, ['endTime' => 'not a date']))];
        yield [\json_encode(\array_merge($minimal, ['launchedAt' => 'not a date']))];
    }
}
