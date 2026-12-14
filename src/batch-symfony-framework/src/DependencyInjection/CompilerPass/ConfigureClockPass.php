<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection\CompilerPass;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Yokai\Batch\Clock\SystemClock;

/**
 * This compiler pass chooses the {@see ClockInterface} giving the dates of job executions.
 * It is the "yokai_batch.clock" service when the application defines it,
 * else the clock of the application (the "clock" service, or the {@see ClockInterface} alias) when there is one,
 * otherwise a {@see SystemClock}.
 * It runs as a compiler pass, because the clock of the application may be registered after this bundle extension.
 */
final class ConfigureClockPass implements CompilerPassInterface
{
    /**
     * The id of the clock service used by the library.
     */
    public const CLOCK = 'yokai_batch.clock';

    public function process(ContainerBuilder $container): void
    {
        if ($container->has(self::CLOCK)) {
            return;
        }

        foreach (['clock', ClockInterface::class] as $applicationClock) {
            if ($container->has($applicationClock)) {
                $container->setAlias(self::CLOCK, $applicationClock);

                return;
            }
        }

        $container->register(self::CLOCK, SystemClock::class);
    }
}
