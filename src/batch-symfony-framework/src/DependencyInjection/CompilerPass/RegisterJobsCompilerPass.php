<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection\CompilerPass;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Form\JobFilterType;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Registry\JobRegistry;

/**
 * Find tagged {@see JobInterface} and register these in {@see JobRegistry}.
 */
final class RegisterJobsCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, string> $serviceIdPerName */
        $serviceIdPerName = [];
        foreach ($container->findTaggedServiceIds('yokai_batch.job') as $serviceId => $tags) {
            $this->assertIsJob($container, $serviceId);
            foreach ($this->getJobNames($serviceId, $tags) as $name) {
                if (isset($serviceIdPerName[$name]) && $serviceIdPerName[$name] !== $serviceId) {
                    throw new LogicException(\sprintf(
                        'Job name "%s" is used by both "%s" and "%s" services. Every job must have a unique name.',
                        $name,
                        $serviceIdPerName[$name],
                        $serviceId,
                    ));
                }

                $serviceIdPerName[$name] = $serviceId;
            }
        }

        $jobs = \array_map(fn(string $serviceId) => new Reference($serviceId), $serviceIdPerName);

        $container->getDefinition(JobRegistry::class)
            ->setArgument('$jobs', ServiceLocatorTagPass::register($container, $jobs));

        if ($container->hasDefinition(JobFilterType::class)) {
            $container->getDefinition(JobFilterType::class)
                ->setArgument('$jobs', \array_keys($jobs));
        }
    }

    /**
     * A service must implement {@see JobInterface} to be registered as a job.
     * When its class is not known yet (a child definition, a factory without class), the check is skipped.
     */
    private function assertIsJob(ContainerBuilder $container, string $serviceId): void
    {
        $class = $container->getParameterBag()->resolveValue($container->findDefinition($serviceId)->getClass());
        $reflection = \is_string($class) ? $container->getReflectionClass($class, false) : null;
        if ($reflection === null || \is_a($reflection->getName(), JobInterface::class, true)) {
            return;
        }

        throw new LogicException(\sprintf(
            'Service "%s" is tagged "yokai_batch.job", but its class "%s" does not implement "%s".',
            $serviceId,
            $reflection->getName(),
            JobInterface::class,
        ));
    }

    /**
     * The names come from the "job" attribute of the tags (set by the {@see AsJob} attribute, or manually).
     * A tag without name (the autoconfiguration of every {@see JobInterface} for instance)
     * is ignored when the service has a named one, and the job is named after the service id otherwise.
     *
     * @param array<mixed> $tags
     *
     * @return list<string>
     */
    private function getJobNames(string $serviceId, array $tags): array
    {
        $names = [];
        foreach ($tags as $attributes) {
            if (\is_array($attributes) && isset($attributes['job']) && \is_string($attributes['job'])) {
                $names[] = $attributes['job'];
            }
        }

        return $names !== [] ? \array_values(\array_unique($names)) : [$serviceId];
    }
}
