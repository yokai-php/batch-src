<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\SonataAdminTemplating;
use Yokai\Batch\Exception\InvalidArgumentException;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;

/**
 * Configuration for yokai/batch Symfony Bundle.
 *
 * @phpstan-type Config array{
 *      storage: StorageConfig,
 *      launcher: LauncherConfig,
 *      parameters: ParametersConfig,
 *      id: string,
 *      ui: UserInterfaceConfig,
 *      logging: LoggingConfig,
 *      warnings: WarningsConfig,
 *      progress: ProgressConfig,
 *      stale_executions: StaleExecutionsConfig,
 *  }
 * @phpstan-type StaleExecutionsConfig array{
 *      default_threshold: string,
 *      jobs: array<string, string>,
 *  }
 * @phpstan-type ProgressConfig array{
 *      interval: int|float,
 *      jobs: array<string, int|float>,
 *  }
 * @phpstan-type WarningPolicyConfig array{
 *      thresholds: array<int, 'full'|'reduced'|'none'>|null,
 *      traces: array<int, 'full'|'reduced'|'none'>|null,
 *      service: string|null,
 *  }
 * @phpstan-type WarningsConfig array{
 *      thresholds: array<int, 'full'|'reduced'|'none'>|null,
 *      traces: array<int, 'full'|'reduced'|'none'>|null,
 *      service: string|null,
 *      jobs: array<string, WarningPolicyConfig>,
 *  }
 * @phpstan-type LoggingConfig array{
 *      type: 'memory'|'null'|'stream'|'service',
 *      service: string|null,
 *      stream: array{
 *          directory: string,
 *          sub_directories: int,
 *          chars_per_directory: int,
 *          processors: list<string>,
 *          formatter: string|null,
 *      },
 *  }
 * @phpstan-type StorageConfig array{
 *      dsn?: string,
 *      service?: string,
 *      dbal?: array{
 *          connection: string,
 *          table: string,
 *      },
 *      filesystem: array{
 *          serializer: string,
 *          dir: string,
 *      },
 *  }
 * @phpstan-type LauncherConfig array{
 *      default: string|null,
 *      launchers: array<string, string>,
 *      routing?: array<string, string>,
 *      messenger?: array{
 *          routing: array<string, string>,
 *      },
 *  }
 * @phpstan-type ParametersConfig array{
 *      global: array<string, mixed>,
 *      per_job: array<string, array<string, mixed>>,
 *  }
 * @phpstan-type UserInterfaceConfig array{
 *      enabled: bool,
 *      security: array{
 *          attributes: array{
 *              list: string,
 *              view: string,
 *              traces: string,
 *              logs: string,
 *              stop: string,
 *          },
 *      },
 *      templating: array{
 *          prefix: string|null,
 *          service: string|null,
 *          base_template: string|null,
 *      },
 *      pagination: array{
 *          page_size: int,
 *          page_range: int,
 *      },
 *  }
 */
final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        /** @var ArrayNodeDefinition $root */
        $root = ($treeBuilder = new TreeBuilder('yokai_batch'))->getRootNode();

        $root
            ->children()
                ->append($this->storage())
                ->append($this->launcher())
                ->append($this->parameters())
                ->append($this->id())
                ->append($this->ui())
                ->append($this->logging())
                ->append($this->warnings())
                ->append($this->progress())
                ->append($this->staleExecutions())
            ->end()
        ;

        return $treeBuilder;
    }

    private function storage(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('storage'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->beforeNormalization()
                ->ifString()
                ->then(fn(string $value) => ['dsn' => $value])
            ->end()
            ->children()
                ->scalarNode('dsn')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(fn(string $value) => !Dsn::isValid($value))
                            ->thenInvalid('Invalid job execution storage DSN.')
                    ->end()
                ->end()
                ->arrayNode('filesystem')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('dir')
                            ->defaultValue('%kernel.project_dir%/var/batch')
                        ->end()
                        ->scalarNode('serializer')
                            ->defaultValue(JsonJobExecutionSerializer::class)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('dbal')
                    ->children()
                        ->scalarNode('connection')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('table')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('service')
                ->end()
            ->end()
        ;

        return $node;
    }

    private function launcher(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('launcher'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->scalarNode('default')
                    ->defaultValue('simple')
                ->end()
                ->arrayNode('launchers')
                    ->defaultValue(['simple' => 'simple://simple'])
                    ->useAttributeAsKey('name')
                    ->scalarPrototype()
                        ->validate()
                            ->ifTrue(fn(string $value) => !Dsn::isValid($value))
                                ->thenInvalid('Invalid job launcher DSN.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('routing')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->scalarPrototype()->end()
                ->end()
                ->arrayNode('messenger')
                    ->children()
                        ->arrayNode('routing')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('name')
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function parameters(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('parameters'))->getRootNode();

        $isStringAssociativeArray = function (mixed $value): bool {
            if (!\is_array($value)) {
                return false;
            }

            foreach (\array_keys($value) as $key) {
                if (!\is_string($key)) {
                    return false;
                }
            }

            return true;
        };

        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('global')
                    ->useAttributeAsKey('name')
                    ->variablePrototype()->end()
                ->end()
                ->arrayNode('per_job')
                    ->useAttributeAsKey('name')
                    ->variablePrototype()
                        ->validate()
                            ->ifTrue(fn(mixed $value) => !$isStringAssociativeArray($value))
                                ->thenInvalid('Should be an array<string, mixed>.')
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function id(): NodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('root'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->enumNode('id')
                    ->values(JobExecutionIdGeneratorDefinitionFactory::TYPES)
                    ->defaultValue(JobExecutionIdGeneratorDefinitionFactory::DEFAULT)
                ->end()
            ->end()
        ;

        return $node->getChildNodeDefinitions()['id'];
    }

    private function ui(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('ui'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->canBeEnabled()
            ->children()
                ->arrayNode('templating')
                    ->addDefaultsIfNotSet()
                    ->beforeNormalization()
                        ->always(function (string|array $value) {
                            if (\is_string($value)) {
                                $value = match ($value) {
                                    'bootstrap5' => ['prefix' => '@YokaiBatch/bootstrap5', 'service' => null],
                                    'sonata4' => ['service' => SonataAdminTemplating::class, 'prefix' => null],
                                    'bootstrap4' => throw new \InvalidArgumentException(
                                        'The "bootstrap4" templating was removed in 1.0: use "bootstrap5",'
                                        . ' or copy the templates into your application (see UPGRADE-1.0.md).',
                                    ),
                                    'sonata' => throw new \InvalidArgumentException(
                                        'The "sonata" templating was renamed "sonata4" in 1.0 (see UPGRADE-1.0.md).',
                                    ),
                                    default => throw new \InvalidArgumentException(\sprintf(
                                        'Unknown templating shortcut "%s", expected one of "bootstrap5", "sonata4".',
                                        $value,
                                    )),
                                };
                            }

                            $prefix = \is_string($value['prefix'] ?? null) ? \rtrim($value['prefix'], '/') : null;
                            if ($prefix === '@YokaiBatch/bootstrap4') {
                                throw new \InvalidArgumentException(
                                    'The "@YokaiBatch/bootstrap4" templates were removed in 1.0: use "@YokaiBatch/bootstrap5",'
                                    . ' or copy the templates into your application (see UPGRADE-1.0.md).',
                                );
                            }
                            if ($prefix === '@YokaiBatch/sonata') {
                                throw new \InvalidArgumentException(
                                    'The "@YokaiBatch/sonata" templates were moved to "@YokaiBatch/sonata4" in 1.0:'
                                    . ' use the "sonata4" templating (see UPGRADE-1.0.md).',
                                );
                            }

                            if (!isset($value['service']) && !isset($value['prefix'])) {
                                throw new \InvalidArgumentException(
                                    'You must either configure "service" or "prefix".',
                                );
                            }

                            if (isset($value['service']) && isset($value['prefix'])) {
                                throw new \InvalidArgumentException(
                                    'You cannot configure "service" and "prefix" at the same time.',
                                );
                            }

                            return $value;
                        })
                    ->end()
                    ->children()
                        ->scalarNode('service')->defaultNull()->end()
                        ->scalarNode('prefix')->defaultValue('@YokaiBatch/bootstrap5')->end()
                        ->scalarNode('base_template')->defaultValue('base.html.twig')->end()
                    ->end()
                ->end()
                ->arrayNode('security')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('attributes')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('list')
                                    ->defaultValue('IS_AUTHENTICATED')
                                ->end()
                                ->scalarNode('view')
                                    ->defaultValue('IS_AUTHENTICATED')
                                ->end()
                                ->scalarNode('traces')
                                    ->defaultValue('IS_AUTHENTICATED')
                                ->end()
                                ->scalarNode('logs')
                                    ->defaultValue('IS_AUTHENTICATED')
                                ->end()
                                ->scalarNode('stop')
                                    ->defaultValue('IS_AUTHENTICATED')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('pagination')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('page_size')
                            ->defaultValue(20)
                            ->min(1)
                        ->end()
                        ->integerNode('page_range')
                            ->defaultValue(2)
                            ->min(1)
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function logging(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('logging'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->enumNode('type')
                    ->values(['memory', 'null', 'stream', 'service'])
                    ->defaultValue('memory')
                ->end()
                ->scalarNode('service')
                    ->defaultNull()
                ->end()
                ->arrayNode('stream')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('directory')
                            ->defaultValue('%kernel.logs_dir%/batch')
                        ->end()
                        ->integerNode('sub_directories')
                            ->defaultValue(0)
                            ->min(0)
                        ->end()
                        ->integerNode('chars_per_directory')
                            ->defaultValue(2)
                            ->min(1)
                        ->end()
                        ->arrayNode('processors')
                            ->scalarPrototype()->end()
                        ->end()
                        ->scalarNode('formatter')
                            ->defaultNull()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(function (array $value): bool {
                            /** @var array{sub_directories: int, chars_per_directory: int} $value */
                            return $value['sub_directories'] * $value['chars_per_directory'] > 32;
                        })
                            ->thenInvalid('"sub_directories" * "chars_per_directory" must not exceed 32.')
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function warnings(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('warnings'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->append($this->warningThresholds('thresholds'))
                ->append($this->warningThresholds('traces'))
                ->scalarNode('service')
                    ->defaultNull()
                ->end()
                ->arrayNode('jobs')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->append($this->warningThresholds('thresholds'))
                            ->append($this->warningThresholds('traces'))
                            ->scalarNode('service')
                                ->defaultNull()
                            ->end()
                        ->end()
                        ->validate()
                            ->ifTrue($this->warningPolicyIsAmbiguous(...))
                                ->thenInvalid('Configure either a "service", or "thresholds" and "traces".')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue($this->warningPolicyIsAmbiguous(...))
                    ->thenInvalid('Configure either a "service", or "thresholds" and "traces".')
            ->end()
        ;

        return $node;
    }

    private function progress(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('progress'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->floatNode('interval')
                    ->info('Seconds between two stores of the progress of a job, 0 to store it each time.')
                    ->min(0)
                    ->defaultValue(JobExecutionTicker::DEFAULT_INTERVAL)
                    ->validate()
                        ->ifTrue($this->isNotFinite(...))
                        ->thenInvalid('The interval must be a finite number of seconds.')
                    ->end()
                ->end()
                ->arrayNode('jobs')
                    ->info('The interval of some jobs, by job name.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->floatPrototype()
                        ->min(0)
                        ->validate()
                            ->ifTrue($this->isNotFinite(...))
                            ->thenInvalid('The interval must be a finite number of seconds.')
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function staleExecutions(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('stale_executions'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->scalarNode('default_threshold')
                    ->info(
                        'How long a running job can be silent before its process is considered dead, like "2 hours".',
                    )
                    ->defaultValue(FailStaleJobExecutionsJob::DEFAULT_THRESHOLD)
                    ->validate()
                        ->ifTrue($this->isNotThreshold(...))
                        ->thenInvalid('The threshold must be a positive relative duration, like "2 hours", got %s.')
                    ->end()
                ->end()
                ->arrayNode('jobs')
                    ->info('The threshold of some jobs, by job name.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->scalarPrototype()
                        ->validate()
                            ->ifTrue($this->isNotThreshold(...))
                            ->thenInvalid('The threshold must be a positive relative duration, like "2 hours", got %s.')
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function isNotThreshold(mixed $threshold): bool
    {
        if (!\is_string($threshold)) {
            return true;
        }

        try {
            FailStaleJobExecutionsJob::threshold($threshold);
        } catch (InvalidArgumentException) {
            return true;
        }

        return false;
    }

    private function isNotFinite(int|float $interval): bool
    {
        return !\is_finite((float)$interval);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function warningPolicyIsAmbiguous(array $config): bool
    {
        return isset($config['service']) && (isset($config['thresholds']) || isset($config['traces']));
    }

    /**
     * Upper rank (included) of each threshold => detail kept up to this rank, for instance {100: full, 1000: reduced}.
     */
    private function warningThresholds(string $name): NodeDefinition
    {
        $details = \array_map(fn(Detail $detail) => $detail->value, Detail::cases());

        return (new TreeBuilder($name, 'variable'))->getRootNode()
            ->defaultNull()
            ->validate()
                ->always(function (mixed $thresholds) use ($details): array|null {
                    if ($thresholds === null) {
                        return null;
                    }
                    if (!\is_array($thresholds)) {
                        throw new \InvalidArgumentException('Should be a map of rank => detail.');
                    }

                    $normalized = [];
                    foreach ($thresholds as $rank => $detail) {
                        if (!\is_int($rank) || $rank < 1) {
                            throw new \InvalidArgumentException(
                                \sprintf('The rank of a threshold must be a positive integer, got "%s".', $rank),
                            );
                        }
                        if (!\in_array($detail, $details, true)) {
                            throw new \InvalidArgumentException(\sprintf(
                                'The detail of a threshold must be one of "%s", got %s.',
                                \implode('", "', $details),
                                \json_encode($detail),
                            ));
                        }
                        $normalized[$rank] = $detail;
                    }

                    return $normalized;
                })
            ->end()
        ;
    }
}
