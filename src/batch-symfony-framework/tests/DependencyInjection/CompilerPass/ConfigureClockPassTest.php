<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Symfony\Framework\DependencyInjection\CompilerPass;

use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection\CompilerPass\ConfigureClockPass;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Test\Clock\FrozenClock;

final class ConfigureClockPassTest extends TestCase
{
    public function testApplicationClockService(): void
    {
        $container = $this->process(function (ContainerBuilder $container) {
            $container->register('clock', Clock::class);
            $container->register('app.clock', FrozenClock::class);
            $container->setAlias(ClockInterface::class, 'app.clock');
        });

        self::assertSame('clock', (string)$container->getAlias(ConfigureClockPass::CLOCK));
    }

    public function testClockDefinedForTheBatch(): void
    {
        $container = $this->process(function (ContainerBuilder $container) {
            $container->register('clock', Clock::class);
            $container->register(ConfigureClockPass::CLOCK, FrozenClock::class);
        });

        self::assertFalse($container->hasAlias(ConfigureClockPass::CLOCK));
        self::assertSame(FrozenClock::class, $container->getDefinition(ConfigureClockPass::CLOCK)->getClass());
    }

    public function testClockAliasedForTheBatch(): void
    {
        $container = $this->process(function (ContainerBuilder $container) {
            $container->register('clock', Clock::class);
            $container->register('app.utc_clock', FrozenClock::class);
            $container->setAlias(ConfigureClockPass::CLOCK, 'app.utc_clock');
        });

        self::assertSame('app.utc_clock', (string)$container->getAlias(ConfigureClockPass::CLOCK));
    }

    public function testApplicationClockAlias(): void
    {
        $container = $this->process(function (ContainerBuilder $container) {
            $container->register('app.clock', FrozenClock::class);
            $container->setAlias(ClockInterface::class, 'app.clock');
        });

        self::assertSame(ClockInterface::class, (string)$container->getAlias(ConfigureClockPass::CLOCK));
    }

    public function testNoApplicationClock(): void
    {
        $container = $this->process(function (ContainerBuilder $container) {
        });

        self::assertFalse($container->hasAlias(ConfigureClockPass::CLOCK));
        self::assertSame(SystemClock::class, $container->getDefinition(ConfigureClockPass::CLOCK)->getClass());
    }

    private function process(\Closure $configure): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $configure($container);
        (new ConfigureClockPass())->process($container);

        return $container;
    }
}
