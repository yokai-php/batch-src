<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Convention\Dependency;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Sources\Tests\Convention\Autoload;
use Yokai\Batch\Sources\Tests\Convention\Package;
use Yokai\Batch\Sources\Tests\Convention\Packages;

final class PackagesTest extends TestCase
{
    /**
     * Some package are wrapper around others
     * This map helps to remove false negative
     */
    private const ALIASES = [
        'symfony/twig-bundle' => ['twig/twig'],
        'symfony/security-bundle' => ['symfony/security-core'],
        'symfony/form' => ['symfony/options-resolver'],
        'symfony/http-kernel' => ['symfony/http-foundation'],
    ];

    /**
     * Every individual package must declare explicit dependencies, based on use statements.
     */
    #[DataProvider('packages')]
    public function testPackagesAreUsingRequiredClasses(Package $package): void
    {
        // Read package's composer.json and extract autoload prefixes of
        $requirePrefixes = [
            $package->namespace(), // Package can use itself
            'Composer\\', // Package can use Composer introspection
            'PHPUnit\\', // Package may provide test dummies in sources
        ];
        foreach (\array_merge($package->composer->packages(), $package->composer->suggest()) as $require) {
            if (!\str_contains($require, '/')) {
                continue; // php & extensions
            }

            $add = \array_merge(
                [$require],
                self::ALIASES[$require] ?? [],
            );
            foreach ($add as $name) {
                $requirePackage = Packages::getPackage($name);
                foreach (\array_keys($requirePackage->composer->autoload()) as $prefix) {
                    $requirePrefixes[] = $prefix;
                }
            }
        }

        foreach (Autoload::listFiles($package->sources()) as $path) {
            \preg_match_all('/^use ([^;]+\\\\[^;]+);$/m', \file_get_contents($path), $matches);
            foreach ($matches[1] as $use) {
                foreach ($requirePrefixes as $prefix) {
                    if (\str_starts_with($use, $prefix)) {
                        self::assertTrue(true);

                        continue 2;
                    }
                }
                self::fail(Autoload::getFQCN($path) . ' is using ' . $use . ' which is not in a required package');
            }
        }
    }

    /**
     * If packages are referencing same dependencies, versions should be same.
     */
    public function testPackagesAreUsingSameDependencyVersions(): void
    {
        $requirements = [];
        /** @var Package $package */
        foreach (Packages::listYokaiPackages() as $package) {
            foreach ($package->composer->require() as $dependency => $version) {
                $requirements[$dependency] ??= [];
                $requirements[$dependency][] = $version;
            }
        }

        foreach ($requirements as $dependency => $versions) {
            $distinctVersions = \array_values(\array_unique($versions));
            self::assertCount(
                1,
                $distinctVersions,
                "{$dependency} is configured on the same version : " . \json_encode($distinctVersions),
            );
        }
    }

    /**
     * Packages must require PHPUnit in the same version as the monorepo root,
     * so a package can not drift away from what is actually tested.
     * (Other dependencies can not be compared: CI pins root Symfony versions.)
     */
    #[DataProvider('packages')]
    public function testPackagesPhpunitVersionMatchesRoot(Package $package): void
    {
        $expected = Packages::getRootComposer()->requireDev()['phpunit/phpunit'];

        self::assertSame(
            $expected,
            $package->composer->requireDev()['phpunit/phpunit'] ?? null,
            "{$package->name} requires phpunit/phpunit in a different version than the root composer.json",
        );
    }

    /**
     * Packages PHPUnit configuration must follow the monorepo one (schema, and modern "source" element).
     */
    #[DataProvider('packages')]
    public function testPackagesPhpunitConfigurationMatchesRoot(Package $package): void
    {
        $load = static function (string $path): string {
            self::assertFileExists($path);

            return \file_get_contents($path);
        };
        $schema = static function (string $xml): string|null {
            \preg_match('#noNamespaceSchemaLocation="([^"]+)"#', $xml, $matches);

            return $matches[1] ?? null;
        };

        $root = $load(__DIR__ . '/../../../phpunit.xml');
        $xml = $load($package->path . '/phpunit.xml');

        self::assertSame($schema($root), $schema($xml), "{$package->name} phpunit.xml uses another schema than root");
        self::assertStringNotContainsString(
            '<coverage>',
            $xml,
            "{$package->name} phpunit.xml uses deprecated <coverage>, use <source>",
        );
    }

    /**
     * Packages must require other yokai packages in the version of the branch they live on,
     * which is declared by the "branch-alias" of the monorepo root (ex: "1.x-dev" => "^1.0.0").
     */
    #[DataProvider('packages')]
    public function testPackagesRequireCurrentYokaiVersion(Package $package): void
    {
        $aliases = Packages::getRootComposer()->extra()['branch-alias'] ?? [];
        self::assertCount(1, $aliases, 'Root composer.json must declare exactly one branch-alias.');
        \preg_match('/^(\d+)(?:\.(\d+))?\.x-dev$/', \reset($aliases), $matches);
        self::assertNotEmpty($matches, 'Root branch-alias must look like "1.x-dev" or "0.9.x-dev".');
        $expectedVersion = '^' . $matches[1] . '.' . ($matches[2] ?? '0') . '.0';

        $expected = [];
        $actual = [];
        foreach ($package->composer->require() as $require => $version) {
            if (\str_starts_with($require, 'yokai/')) {
                $expected[$require] = $expectedVersion;
                $actual[$require] = $version;
            }
        }

        self::assertSame(
            $expected,
            $actual,
            "{$package->name} must require yokai/* packages in version {$expectedVersion}.",
        );
    }

    public static function packages(): iterable
    {
        /** @var Package $package */
        foreach (Packages::listYokaiPackages() as $package) {
            yield $package->name => [$package];
        }
    }
}
