<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Logger\File;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Yokai\Batch\Logger\File\LogLineFormatter;

final class LogLineFormatterTest extends TestCase
{
    #[DataProvider('levels')]
    public function testLevels(mixed $level, string $expected): void
    {
        self::assertSame(
            "[2026-12-12 13:14:15] {$expected}: Message []",
            (new LogLineFormatter())->format(new DateTimeImmutable('2026-12-12 13:14:15'), $level, 'Message', []),
        );
    }

    public static function levels(): \Generator
    {
        yield [LogLevel::DEBUG, 'DEBUG'];
        yield [LogLevel::INFO, 'INFO'];
        yield [LogLevel::NOTICE, 'NOTICE'];
        yield [LogLevel::WARNING, 'WARNING'];
        yield [LogLevel::ERROR, 'ERROR'];
        yield [LogLevel::CRITICAL, 'CRITICAL'];
        yield [LogLevel::ALERT, 'ALERT'];
        yield [LogLevel::EMERGENCY, 'EMERGENCY'];
        yield 'unknown level' => ['unknown', ''];
        yield 'not a string' => [300, ''];
    }

    public function testContext(): void
    {
        self::assertSame(
            '[2026-12-12 13:14:15] INFO: Item imported {"id":42,"name":"Fran\u00e7ois","path":"a\/b"}',
            (new LogLineFormatter())->format(
                new DateTimeImmutable('2026-12-12 13:14:15'),
                LogLevel::INFO,
                new class implements \Stringable {
                    public function __toString(): string
                    {
                        return 'Item imported';
                    }
                },
                ['id' => 42, 'name' => 'François', 'path' => 'a/b'],
            ),
        );
    }

    public function testNewLinesOfTheMessageAreReplaced(): void
    {
        self::assertSame(
            '[2026-12-12 13:14:15] ERROR: First line second line third line fourth line {"trace":"#0\nfoo"}',
            (new LogLineFormatter())->format(
                new DateTimeImmutable('2026-12-12 13:14:15'),
                LogLevel::ERROR,
                "First line\nsecond line\r\nthird line\rfourth line",
                ['trace' => "#0\nfoo"],
            ),
        );
    }

    public function testInvalidUtf8IsReplaced(): void
    {
        // an item read from a ISO-8859-1 file
        $name = "Fran\xE7ois";

        self::assertSame(
            '[2026-12-12 13:14:15] WARNING: Invalid item {"name":"Fran\ufffdois"}',
            (new LogLineFormatter())->format(
                new DateTimeImmutable('2026-12-12 13:14:15'),
                LogLevel::WARNING,
                'Invalid item',
                ['name' => $name],
            ),
        );
    }

    public function testValuesThatCannotBeEncodedAreReplaced(): void
    {
        $resource = \fopen('php://memory', 'r');

        self::assertSame(
            '[2026-12-12 13:14:15] INFO: Message {"ratio":0,"resource":null,"valid":true}',
            (new LogLineFormatter())->format(
                new DateTimeImmutable('2026-12-12 13:14:15'),
                LogLevel::INFO,
                'Message',
                ['ratio' => \NAN, 'resource' => $resource, 'valid' => true],
            ),
        );
    }

    public function testContextTooDeepToBeEncoded(): void
    {
        $context = [];
        for ($i = 0; $i < 600; $i++) {
            $context = [$context];
        }

        $line = (new LogLineFormatter())->format(
            new DateTimeImmutable('2026-12-12 13:14:15'),
            LogLevel::INFO,
            'Message',
            $context,
        );

        // the deepest arrays are replaced
        self::assertStringStartsWith('[2026-12-12 13:14:15] INFO: Message [[[', $line);
        self::assertStringEndsWith(']]]', $line);
    }

    public function testMessageThatCannotBeConvertedToAString(): void
    {
        self::assertSame(
            '[2026-12-12 13:14:15] INFO: (message that cannot be converted to a string) []',
            (new LogLineFormatter())->format(
                new DateTimeImmutable('2026-12-12 13:14:15'),
                LogLevel::INFO,
                new class implements \Stringable {
                    public function __toString(): string
                    {
                        throw new \RuntimeException('Cannot be converted');
                    }
                },
                [],
            ),
        );
    }

    public function testContextThatCannotBeEncoded(): void
    {
        self::assertSame(
            '[2026-12-12 13:14:15] INFO: Message {}',
            (new LogLineFormatter())->format(
                new DateTimeImmutable('2026-12-12 13:14:15'),
                LogLevel::INFO,
                'Message',
                [
                    'item' => new class implements \JsonSerializable {
                        public function jsonSerialize(): mixed
                        {
                            throw new \RuntimeException('Cannot be encoded');
                        }
                    },
                ],
            ),
        );
    }
}
