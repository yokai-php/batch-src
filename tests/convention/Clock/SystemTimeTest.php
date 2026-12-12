<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Convention\Clock;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Bridge\Doctrine\DBAL\JobExecutionRowNormalizer;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Sources\Tests\Convention\Autoload;
use Yokai\Batch\Sources\Tests\Convention\Package;
use Yokai\Batch\Sources\Tests\Convention\Packages;

/**
 * Every date set by the library comes from a PSR-20 clock, so applications and tests can control it.
 * Only {@see SystemClock} reads the time of the system.
 */
final class SystemTimeTest extends TestCase
{
    /**
     * Classes allowed to create a date object: they parse stored dates, with a format that contains every field.
     */
    private const DATE_PARSERS = [
        JobExecutionRowNormalizer::class,
        JsonJobExecutionSerializer::class,
    ];

    private const DATE_CLASSES = ['datetime', 'datetimeimmutable'];

    private const TIME_FUNCTIONS = [
        'time',
        'microtime',
        'hrtime',
        'date',
        'gmdate',
        'idate',
        'getdate',
        'localtime',
        'gettimeofday',
        'mktime',
        'gmmktime',
        'strtotime',
        'strftime',
        'gmstrftime',
        'date_create',
        'date_create_immutable',
        'date_create_from_format',
        'date_create_immutable_from_format',
    ];

    #[DataProvider('packages')]
    public function testSourcesDoNotReadTheSystemTime(Package $package): void
    {
        foreach (Autoload::listFiles($package->sources()) as $path) {
            $class = Autoload::getFQCN($path);
            if ($class === SystemClock::class) {
                continue;
            }

            self::assertSame(
                [],
                self::readsOfTheSystemTime(
                    (string)\file_get_contents($path),
                    \in_array($class, self::DATE_PARSERS, true)
                ),
                "{$class} reads the time of the system, use a Psr\\Clock\\ClockInterface instead.",
            );
        }
    }

    public static function packages(): iterable
    {
        /** @var Package $package */
        foreach (Packages::listYokaiPackages() as $package) {
            yield $package->name => [$package];
        }
    }

    /**
     * The guard must catch every way of reading the time, not only the obvious ones.
     */
    #[DataProvider('codes')]
    public function testDetection(string $code, bool $reads, bool $parser = false): void
    {
        self::assertSame($reads, self::readsOfTheSystemTime("<?php\nnamespace App;\n{$code}", $parser) !== []);
    }

    public static function codes(): iterable
    {
        yield ['new \DateTimeImmutable();', true];
        yield ['new \DateTimeImmutable;', true];
        yield ['new \DateTime("now");', true];
        yield ['new \DateTimeImmutable("today");', true];
        yield ['new \DateTimeImmutable("");', true];
        yield ['new \DateTimeImmutable("+1 hour");', true];
        yield ['new \DateTimeImmutable(timezone: $tz);', true];
        yield ["use DateTimeImmutable;\nnew DateTimeImmutable();", true];
        yield ["use DateTimeImmutable as Dt;\nnew Dt();", true];
        yield ['\DateTimeImmutable::createFromFormat("H:i", "10:00");', true];
        yield ["use DateTime;\nDateTime::createFromFormat('H:i', '10:00');", true];
        yield ['\time();', true];
        yield ['time();', true];
        yield ['getdate();', true];
        yield ['gettimeofday();', true];
        yield ['idate("Y");', true];
        yield ['date_create();', true];
        yield ['$_SERVER["REQUEST_TIME"];', true];
        yield ['\DateTimeImmutable::createFromFormat("Y-m-d H:i:s", $date);', false, true];
        yield ['new \DateTimeZone("UTC");', false];
        yield ['\date_default_timezone_get();', false];
        yield ['$this->date();', false];
        yield ['self::date();', false];
        yield ['function date(): string {}', false];
        yield ['new Date();', false];
        yield ['$clock->now();', false];
        yield ['// new \DateTimeImmutable();', false];
    }

    /**
     * @return list<string> the reads of the time of the system found in the code
     */
    private static function readsOfTheSystemTime(string $code, bool $parser): array
    {
        $tokens = \array_values(\array_filter(
            \token_get_all($code),
            fn($token) => !\is_array($token) || !\in_array(
                $token[0],
                [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT],
                true
            ),
        ));
        $text = fn(int $index): string => \is_array(
            $tokens[$index] ?? null
        ) ? $tokens[$index][1] : (string)($tokens[$index] ?? '');
        $id = fn(int $index): int|string => \is_array(
            $tokens[$index] ?? null
        ) ? $tokens[$index][0] : (string)($tokens[$index] ?? '');
        $nameTokens = [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED];

        // aliases of the "use" statements: alias => fully qualified name
        $aliases = [];
        $depth = 0;
        foreach ($tokens as $index => $token) {
            if ($token === '{' || $id($index) === \T_CURLY_OPEN || $id($index) === \T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($token === '}') {
                $depth--;
            } elseif ($depth === 0 && $id($index) === \T_USE && \in_array($id($index + 1), $nameTokens, true)) {
                $name = \ltrim($text($index + 1), '\\');
                $alias = $id($index + 2) === \T_AS ? $text($index + 3) : \substr(
                    (string)\strrchr('\\' . $name, '\\'),
                    1
                );
                $aliases[\strtolower($alias)] = \strtolower($name);
            }
        }
        $isDateClass = function (int $index) use ($text, $id, $aliases, $nameTokens): bool {
            if (!\in_array($id($index), $nameTokens, true)) {
                return false;
            }
            $name = \strtolower($text($index));
            $resolved = \str_starts_with($name, '\\') ? \substr($name, 1) : ($aliases[$name] ?? null);

            return \in_array($resolved, self::DATE_CLASSES, true);
        };

        $reads = [];
        foreach ($tokens as $index => $token) {
            $previous = $id($index - 1);
            if ($id($index) === \T_NEW && $isDateClass($index + 1)) {
                $reads[] = 'new ' . $text($index + 1);
            } elseif (
                !$parser
                && $isDateClass($index)
                && $id($index + 1) === \T_DOUBLE_COLON
                && \str_starts_with(\strtolower($text($index + 2)), 'createfrom')
            ) {
                $reads[] = $text($index) . '::' . $text($index + 2);
            } elseif (
                \in_array($id($index), [\T_STRING, \T_NAME_FULLY_QUALIFIED], true)
                && \in_array(\strtolower(\ltrim($text($index), '\\')), self::TIME_FUNCTIONS, true)
                && $text($index + 1) === '('
                && !\in_array(
                    $previous,
                    [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON, \T_FUNCTION, \T_NEW],
                    true
                )
            ) {
                $reads[] = $text($index) . '()';
            } elseif (\str_contains($text($index), 'REQUEST_TIME')) {
                $reads[] = 'REQUEST_TIME';
            }
        }

        return $reads;
    }
}
