<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Symfony\Validator;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Yokai\Batch\Bridge\Symfony\Validator\SkipItemOnViolations;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\TieredWarningPolicy;
use Yokai\Batch\Tests\Bridge\Symfony\Validator\Fixtures\EmptyClass;
use Yokai\Batch\Tests\Bridge\Symfony\Validator\Fixtures\StringableClass;

final class SkipItemOnViolationsTest extends TestCase
{
    #[DataProvider('provider')]
    public function test(array $violations, array $expectedViolations): void
    {
        $execution = JobExecution::createRoot('123', 'testing', new InMemoryJobExecutionLogger(new SystemClock()));
        $cause = new SkipItemOnViolations(new ConstraintViolationList($violations));
        $cause->report($execution, 'itemIndex', 'item');

        self::assertSame(1, $execution->getSummary()->get('invalid'));
        // The warning is logged as a short mention, the violations are only in the warning
        self::assertStringEndsWith(
            'WARNING: Violations were detected by validator on item itemIndex. []' . \PHP_EOL,
            $execution->getLogger()->getLogsContent(),
        );
        self::assertCount(1, $execution->getWarnings());
        self::assertSame('Violations were detected by validator.', $execution->getWarnings()[0]->getMessage());
        self::assertSame([], $execution->getWarnings()[0]->getParameters());
        // The default warning policy reduces the context: the violations are encoded in JSON
        self::assertSame(
            [
                'itemIndex' => 'itemIndex',
                'item' => 'item',
                'violations' => \json_encode($expectedViolations, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            ],
            $execution->getWarnings()[0]->getContext(),
        );

        $execution = JobExecution::createRoot(
            '123',
            'testing',
            new NullJobExecutionLogger(),
            warningPolicy: TieredWarningPolicy::unbounded(),
        );
        $cause->report($execution, 'itemIndex', 'item');
        self::assertSame(
            ['itemIndex' => 'itemIndex', 'item' => 'item', 'violations' => $expectedViolations],
            $execution->getWarnings()[0]->getContext(),
        );
    }

    public function testItemIsNotKept(): void
    {
        $execution = JobExecution::createRoot(
            '123',
            'testing',
            new NullJobExecutionLogger(),
            warningPolicy: new TieredWarningPolicy([1 => Detail::Full], []),
        );
        $cause = new SkipItemOnViolations(
            new ConstraintViolationList([new ConstraintViolation('Invalid.', null, [], null, 'path', 'value')]),
        );
        $cause->report($execution, 1, new EmptyClass());
        $cause->report($execution, 2, new EmptyClass());

        self::assertSame(2, $execution->getSummary()->get('invalid'));
        self::assertSame(2, $execution->countWarnings());
        self::assertCount(1, $execution->getWarnings());
        self::assertSame(
            [
                'itemIndex' => 1,
                'item' => EmptyClass::class,
                'violations' => ['path: Invalid. (invalid value: value)'],
            ],
            $execution->getWarnings()[0]->getContext(),
        );
    }

    public static function provider(): \Generator
    {
        $violation = fn(string $message, $value) => new ConstraintViolation(
            $message,
            $message,
            [],
            null,
            'property.path',
            $value
        );
        $message = fn(string $message, string $value) => "property.path: $message (invalid value: $value)";

        yield 'empty string' => [
            [$violation('This value should not be blank.', '')],
            [$message('This value should not be blank.', '""')],
        ];
        yield 'null' => [
            [$violation('This value should not be null.', null)],
            [$message('This value should not be null.', 'NULL')],
        ];
        yield 'string' => [
            [$violation('This value should be null.', 'string')],
            [$message('This value should be null.', 'string')],
        ];
        yield 'int' => [
            [$violation('This value should be null.', 1)],
            [$message('This value should be null.', '1')],
        ];
        yield 'array' => [
            [$violation('This collection should contain exactly 0 elements.', [1, 2])],
            [$message('This collection should contain exactly 0 elements.', '1, 2')],
        ];
        yield 'date' => [
            [$violation('This value should be null.', new DateTimeImmutable('2021-09-23T12:09:32+02:00'))],
            [$message('This value should be null.', '2021-09-23T12:09:32+02:00')],
        ];
        yield 'Stringable object' => [
            [$violation('This value should be null.', new StringableClass())],
            [$message('This value should be null.', '__toString')],
        ];
        yield 'not Stringable object' => [
            [$violation('This value should be null.', new EmptyClass())],
            [$message('This value should be null.', EmptyClass::class)],
        ];
        yield 'resource' => [
            [$violation('This value should be null.', \fopen(__FILE__, 'r'))],
            [$message('This value should be null.', 'resource')],
        ];
    }
}
