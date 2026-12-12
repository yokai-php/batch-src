<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Convention\Clock;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Sources\Tests\Convention\Autoload;
use Yokai\Batch\Sources\Tests\Convention\Package;
use Yokai\Batch\Sources\Tests\Convention\Packages;

/**
 * Every date set by the library comes from a PSR-20 clock, so applications and tests can control it.
 * Only {@see SystemClock} reads the time of the system.
 */
final class SystemTimeTest extends TestCase
{
    private const PATTERNS = [
        'new DateTime() or new DateTime("now")' => '/new\s+\\\\?DateTime(?:Immutable)?\s*\(\s*(?:\)|[\'"]now[\'"])/i',
        'a PHP function reading the time' => '/(?<![\w>:$])(?<!function\s)\\\\?(?:time|microtime|hrtime|date|gmdate|mktime|strtotime|date_create|date_create_immutable)\s*\(/i',
    ];

    #[DataProvider('packages')]
    public function testSourcesDoNotReadTheSystemTime(Package $package): void
    {
        foreach (Autoload::listFiles($package->sources()) as $path) {
            if (Autoload::getFQCN($path) === SystemClock::class) {
                continue;
            }

            $code = self::withoutComments((string)\file_get_contents($path));
            foreach (self::PATTERNS as $description => $pattern) {
                self::assertDoesNotMatchRegularExpression(
                    $pattern,
                    $code,
                    Autoload::getFQCN($path) . " uses {$description}, use a Psr\\Clock\\ClockInterface instead.",
                );
            }
        }
    }

    public static function packages(): iterable
    {
        /** @var Package $package */
        foreach (Packages::listYokaiPackages() as $package) {
            yield $package->name => [$package];
        }
    }

    private static function withoutComments(string $code): string
    {
        $result = '';
        foreach (\token_get_all($code) as $token) {
            if (\is_array($token) && \in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }

            $result .= \is_array($token) ? $token[1] : $token;
        }

        return $result;
    }
}
