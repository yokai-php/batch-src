<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Serializer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\RuntimeException;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\TieredWarningPolicy;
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

    public function testUnserializeAnExecutionSerializedBeforeStopRequests(): void
    {
        $minimal = require __DIR__ . '/fixtures/minimal.array.php';
        unset($minimal['stopRequestedAt'], $minimal['heartbeatAt']);

        $serializer = new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock()));
        $jobExecution = $serializer->unserialize(\json_encode($minimal));

        self::assertNull($jobExecution->getStopRequestedAt());
        self::assertFalse($jobExecution->isStopRequested());
        self::assertNull($jobExecution->getHeartbeatAt());
    }

    public function testWarningsThatWereOnlyCountedRemainCounted(): void
    {
        $jobExecution = JobExecution::createRoot(
            '123',
            'test',
            new NullJobExecutionLogger(),
            warningPolicy: new TieredWarningPolicy([1 => Detail::Full], []),
        );
        $jobExecution->addChildExecution($child = $jobExecution->createChildExecution('child'));
        $jobExecution->addWarning(new Warning('Kept', [], ['itemIndex' => 1, 'row' => ['a', 'b']]));
        $jobExecution->addWarning(new Warning('Counted'));
        $child->addWarning(new Warning('Kept in child'));

        $serializer = new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock()));
        $restored = $serializer->unserialize($serializer->serialize($jobExecution));

        self::assertSame(2, $restored->countWarnings());
        self::assertSame(3, $restored->countAllWarnings());
        self::assertEquals($jobExecution->getWarnings(), $restored->getWarnings());
        self::assertEquals($child->getWarnings(), $restored->getChildExecution('child')?->getWarnings());
        self::assertSame(1, $restored->getWarnings()[0]->getItemIndex());
        // Restored warnings are not logged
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
        yield [\json_encode(\array_merge($minimal, ['stopRequestedAt' => 'not a date']))];
        yield [\json_encode(\array_merge($minimal, ['heartbeatAt' => 'not a date']))];
    }
}
