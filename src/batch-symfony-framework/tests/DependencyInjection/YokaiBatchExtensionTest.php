<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Symfony\Framework\DependencyInjection;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage;
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;
use Yokai\Batch\Bridge\Symfony\Console\RunCommandJobLauncher;
use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection\CompilerPass\ConfigureClockPass;
use Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection\YokaiBatchExtension;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Form\JobFilterType;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\ConfigurableTemplating;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\SonataAdminTemplating;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\TemplatingInterface;
use Yokai\Batch\Bridge\Symfony\Framework\YokaiBatchBundle;
use Yokai\Batch\Bridge\Symfony\Messenger\DispatchMessageJobLauncher;
use Yokai\Batch\Bridge\Symfony\Uid\Factory\RandomBasedUuidJobExecutionIdGenerator;
use Yokai\Batch\Bridge\Symfony\Uid\Factory\TimeBasedUuidJobExecutionIdGenerator;
use Yokai\Batch\Bridge\Symfony\Uid\Factory\UlidJobExecutionIdGenerator;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionIdGeneratorInterface;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\ChainJobExecutionParametersBuilder;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\PerJobJobExecutionParametersBuilder;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\StaticJobExecutionParametersBuilder;
use Yokai\Batch\Factory\JobExecutionParametersBuilderInterface;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Job\FailStaleJobExecutionsJob;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Launcher\JobLauncherInterface;
use Yokai\Batch\Launcher\RoutingJobLauncher;
use Yokai\Batch\Launcher\SimpleJobLauncher;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\TieredWarningPolicy;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;
use Yokai\Batch\Storage\JobExecutionStorageInterface;
use Yokai\Batch\Storage\NullJobExecutionStorage;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Test\Launcher\BufferingJobLauncher;
use Yokai\Batch\Tests\Bridge\Symfony\Framework\Fixtures\DummyJob;
use Yokai\Batch\Tests\Bridge\Symfony\Framework\Fixtures\DummyJobWithName;
use Yokai\Batch\Tests\Bridge\Symfony\Framework\Fixtures\DummyJobWithoutName;

final class YokaiBatchExtensionTest extends TestCase
{
    #[DataProvider('storage')]
    public function testStorage(
        array $config,
        \Closure|null $configure,
        string $storage,
        \Closure|null $assert = null,
    ): void {
        $container = $this->createContainer($config, $configure);

        $jobExecutionStorageService = $this->getDefinition($container, JobExecutionStorageInterface::class);
        self::assertNotNull($jobExecutionStorageService);
        self::assertSame($storage, $jobExecutionStorageService->getClass());

        if ($assert !== null) {
            $assert($jobExecutionStorageService);
        }
    }

    public static function storage(): \Generator
    {
        yield 'Default config' => [
            [],
            null,
            FilesystemJobExecutionStorage::class,
        ];
        yield 'Filesystem with default values' => [
            ['storage' => ['filesystem' => null]],
            null,
            FilesystemJobExecutionStorage::class,
            function (Definition $definition) {
                [$serializer, $loggerFactory, $dir] = $definition->getArguments();
                self::assertInstanceOf(Reference::class, $serializer);
                self::assertSame(JsonJobExecutionSerializer::class, (string)$serializer);
                self::assertInstanceOf(Reference::class, $loggerFactory);
                self::assertSame(JobExecutionLoggerFactoryInterface::class, (string)$loggerFactory);
                self::assertSame('%kernel.project_dir%/var/batch', $dir);
            },
        ];
        yield 'DBAL with default values' => [
            ['storage' => ['dbal' => null]],
            null,
            DoctrineDBALJobExecutionStorage::class,
            function (Definition $definition) {
                [$doctrine, $loggerFactory, $options] = $definition->getArguments();
                self::assertInstanceOf(Reference::class, $doctrine);
                self::assertSame('doctrine', (string)$doctrine);
                self::assertInstanceOf(Reference::class, $loggerFactory);
                self::assertSame(JobExecutionLoggerFactoryInterface::class, (string)$loggerFactory);
                self::assertIsArray($options);
            },
        ];
        yield 'Custom service' => [
            ['storage' => ['service' => NullJobExecutionStorage::class]],
            fn(ContainerBuilder $container) => $container->register(NullJobExecutionStorage::class),
            NullJobExecutionStorage::class,
        ];
        yield 'DSN filesystem' => [
            ['storage' => 'filesystem://%kernel.project_dir%/var/batch'],
            fn(ContainerBuilder $container) => $container->setParameter('kernel.project_dir', __DIR__),
            FilesystemJobExecutionStorage::class,
        ];
        yield 'DSN filesystem absolute path' => [
            ['storage' => 'filesystem:///tmp/batch'],
            null,
            FilesystemJobExecutionStorage::class,
        ];
        yield 'DSN filesystem with serializer' => [
            ['storage' => 'filesystem://tmp/batch?serializer=' . JsonJobExecutionSerializer::class],
            null,
            FilesystemJobExecutionStorage::class,
        ];
        yield 'DSN filesystem without path' => [
            ['storage' => 'filesystem://'],
            null,
            FilesystemJobExecutionStorage::class,
            function (Definition $definition) {
                [$serializer, $loggerFactory, $dir] = $definition->getArguments();
                self::assertInstanceOf(Reference::class, $serializer);
                self::assertSame(JsonJobExecutionSerializer::class, (string)$serializer);
                self::assertInstanceOf(Reference::class, $loggerFactory);
                self::assertSame(JobExecutionLoggerFactoryInterface::class, (string)$loggerFactory);
                self::assertSame('%kernel.project_dir%/var/batch', $dir);
            },
        ];
        yield 'DSN dbal' => [
            ['storage' => 'dbal://default'],
            null,
            DoctrineDBALJobExecutionStorage::class,
            function (Definition $definition) {
                [$doctrine, $loggerFactory, $options] = $definition->getArguments();
                self::assertInstanceOf(Reference::class, $doctrine);
                self::assertSame('doctrine', (string)$doctrine);
                self::assertInstanceOf(Reference::class, $loggerFactory);
                self::assertSame(JobExecutionLoggerFactoryInterface::class, (string)$loggerFactory);
                self::assertSame(['connection' => 'default', 'table' => null], $options);
            },
        ];
        yield 'DSN dbal with explicit null table' => [
            ['storage' => 'dbal://default?table=null'],
            null,
            DoctrineDBALJobExecutionStorage::class,
            function (Definition $definition) {
                self::assertSame(['connection' => 'default', 'table' => null], $definition->getArgument(2));
            },
        ];
        yield 'DSN dbal with custom table' => [
            ['storage' => 'dbal://default?table=acme_job_executions'],
            null,
            DoctrineDBALJobExecutionStorage::class,
            function (Definition $definition) {
                self::assertSame(
                    ['connection' => 'default', 'table' => 'acme_job_executions'],
                    $definition->getArgument(2),
                );
            },
        ];
        yield 'DSN service' => [
            ['storage' => 'service://service?id=' . NullJobExecutionStorage::class],
            fn(ContainerBuilder $container) => $container->register(NullJobExecutionStorage::class),
            NullJobExecutionStorage::class,
        ];
    }

    #[DataProvider('launcher')]
    public function testLauncher(
        array $config,
        \Closure|null $configure,
        array $launchers,
        string $default,
        \Closure|null $assert = null,
    ): void {
        $container = $this->createContainer($config, $configure);

        self::assertSame($default, (string)$container->getAlias(JobLauncherInterface::class));
        foreach ($launchers as $id => $class) {
            self::assertSame($class, $container->getDefinition($id)->getClass());
        }

        if ($assert !== null) {
            $assert($container);
        }
    }

    public static function launcher(): \Generator
    {
        yield 'Default config' => [
            [],
            null,
            ['yokai_batch.job_launcher.simple' => SimpleJobLauncher::class],
            'yokai_batch.job_launcher.simple',
        ];
        yield 'Multiple launchers' => [
            [
                'launcher' => [
                    'default' => 'messenger',
                    'launchers' => [
                        'messenger' => 'messenger://messenger',
                        'console' => 'console://console',
                    ],
                ],
            ],
            null,
            [
                'yokai_batch.job_launcher.messenger' => DispatchMessageJobLauncher::class,
                'yokai_batch.job_launcher.console' => RunCommandJobLauncher::class,
            ],
            'yokai_batch.job_launcher.messenger',
        ];
        yield 'Messenger launcher routing' => [
            [
                'launcher' => [
                    'default' => 'messenger',
                    'launchers' => [
                        'messenger' => 'messenger://messenger',
                    ],
                    'messenger' => [
                        'routing' => [
                            'job1' => 'async',
                            'job2' => 'sync',
                        ],
                    ],
                ],
            ],
            null,
            [
                'yokai_batch.job_launcher.messenger' => DispatchMessageJobLauncher::class,
            ],
            'yokai_batch.job_launcher.messenger',
            function (ContainerBuilder $container) {
                $messengerJobsConfiguration = $container->getDefinition('yokai_batch.job_launcher.messenger')
                    ->getArgument('$messengerJobsConfiguration');
                self::assertInstanceOf(Definition::class, $messengerJobsConfiguration);
                self::assertSame(
                    '%yokai_batch.launcher.messenger_routing%',
                    $messengerJobsConfiguration->getArgument('$routing'),
                );
                self::assertSame(
                    [
                        'job1' => 'async',
                        'job2' => 'sync',
                    ],
                    $container->getParameter('yokai_batch.launcher.messenger_routing'),
                );
            },
        ];
        yield 'Service launcher' => [
            [
                'launcher' => [
                    'default' => 'service',
                    'launchers' => [
                        'service' => 'service://service?service=app.job_launcher',
                    ],
                ],
            ],
            fn(ContainerBuilder $container) => $container->register(
                'app.job_launcher',
                BufferingJobLauncher::class,
            ),
            ['app.job_launcher' => BufferingJobLauncher::class],
            'app.job_launcher',
        ];
        yield 'Routing launcher' => [
            [
                'launcher' => [
                    'default' => 'simple',
                    'launchers' => [
                        'simple' => 'simple://simple',
                        'messenger' => 'messenger://messenger',
                        'console' => 'console://console',
                    ],
                    'routing' => [
                        'job1' => 'messenger',
                        'job2' => 'console',
                    ],
                ],
            ],
            null,
            [
                'yokai_batch.job_launcher.simple' => SimpleJobLauncher::class,
                'yokai_batch.job_launcher.messenger' => DispatchMessageJobLauncher::class,
                'yokai_batch.job_launcher.console' => RunCommandJobLauncher::class,
                'yokai_batch.job_launcher.routing' => RoutingJobLauncher::class,
            ],
            'yokai_batch.job_launcher.routing',
            function (ContainerBuilder $container) {
                self::assertSame(
                    [
                        'job1' => 'messenger',
                        'job2' => 'console',
                    ],
                    $container->getDefinition('yokai_batch.job_launcher.routing')->getArgument('$routing'),
                );
            },
        ];
    }

    #[DataProvider('userInterface')]
    public function testUserInterface(
        array $config,
        \Closure|null $configure,
        \Closure|null $templating,
        array|null $security,
    ): void {
        $container = $this->createContainer($config, $configure);

        if ($templating === null && $security === null) {
            self::assertFalse($container->hasAlias(TemplatingInterface::class));
            self::assertFalse($container->hasParameter('yokai_batch.ui.security_list_attribute'));
            self::assertFalse($container->hasParameter('yokai_batch.ui.security_view_attribute'));
            self::assertFalse($container->hasParameter('yokai_batch.ui.security_traces_attribute'));
            self::assertFalse($container->hasParameter('yokai_batch.ui.security_logs_attribute'));
            self::assertFalse($container->hasParameter('yokai_batch.ui.security_stop_attribute'));
        } else {
            $templatingId = (string)$container->getAlias(TemplatingInterface::class);
            $templating($container->getDefinition($templatingId), $templatingId);

            self::assertSame(
                $security['list'],
                (string)$container->getParameter('yokai_batch.ui.security_list_attribute'),
            );
            self::assertSame(
                $security['view'],
                (string)$container->getParameter('yokai_batch.ui.security_view_attribute'),
            );
            self::assertSame(
                $security['traces'],
                (string)$container->getParameter('yokai_batch.ui.security_traces_attribute'),
            );
            self::assertSame(
                $security['logs'],
                (string)$container->getParameter('yokai_batch.ui.security_logs_attribute'),
            );
            self::assertSame(
                $security['stop'],
                (string)$container->getParameter('yokai_batch.ui.security_stop_attribute'),
            );
        }
    }

    public static function userInterface(): \Generator
    {
        yield 'Default config' => [
            [],
            null,
            null,
            null,
        ];
        yield 'Default when enabled' => [
            ['ui' => ['enabled' => true]],
            null,
            function (Definition $templating) {
                self::assertSame(ConfigurableTemplating::class, $templating->getClass());
                self::assertSame('@YokaiBatch/bootstrap5', $templating->getArgument(0));
                self::assertSame(['base_template' => 'base.html.twig'], $templating->getArgument(1));
            },
            [
                'list' => 'IS_AUTHENTICATED',
                'view' => 'IS_AUTHENTICATED',
                'traces' => 'IS_AUTHENTICATED',
                'logs' => 'IS_AUTHENTICATED',
                'stop' => 'IS_AUTHENTICATED',
            ],
        ];
        yield 'Bootstrap5 shortcut' => [
            ['ui' => ['enabled' => true, 'templating' => 'bootstrap5']],
            null,
            function (Definition $templating) {
                self::assertSame(ConfigurableTemplating::class, $templating->getClass());
                self::assertSame('@YokaiBatch/bootstrap5', $templating->getArgument(0));
                self::assertSame(['base_template' => 'base.html.twig'], $templating->getArgument(1));
            },
            [
                'list' => 'IS_AUTHENTICATED',
                'view' => 'IS_AUTHENTICATED',
                'traces' => 'IS_AUTHENTICATED',
                'logs' => 'IS_AUTHENTICATED',
                'stop' => 'IS_AUTHENTICATED',
            ],
        ];
        yield 'Custom prefix & base template' => [
            [
                'ui' => [
                    'enabled' => true,
                    'templating' => ['prefix' => 'yokai-batch/tailwind', 'base_template' => 'layout.html.twig'],
                ],
            ],
            null,
            function (Definition $templating) {
                self::assertSame(ConfigurableTemplating::class, $templating->getClass());
                self::assertSame('yokai-batch/tailwind', $templating->getArgument(0));
                self::assertSame(['base_template' => 'layout.html.twig'], $templating->getArgument(1));
            },
            [
                'list' => 'IS_AUTHENTICATED',
                'view' => 'IS_AUTHENTICATED',
                'traces' => 'IS_AUTHENTICATED',
                'logs' => 'IS_AUTHENTICATED',
                'stop' => 'IS_AUTHENTICATED',
            ],
        ];
        yield 'Custom service' => [
            ['ui' => ['enabled' => true, 'templating' => ['service' => 'app.yokai_batch_templating']]],
            fn(ContainerBuilder $container) => $container->register(
                'app.yokai_batch_templating',
                ConfigurableTemplating::class,
            ),
            function (Definition $templating, string $id) {
                self::assertSame('app.yokai_batch_templating', $id);
            },
            [
                'list' => 'IS_AUTHENTICATED',
                'view' => 'IS_AUTHENTICATED',
                'traces' => 'IS_AUTHENTICATED',
                'logs' => 'IS_AUTHENTICATED',
                'stop' => 'IS_AUTHENTICATED',
            ],
        ];
        yield 'Sonata4 with custom roles' => [
            [
                'ui' => [
                    'enabled' => true,
                    'templating' => 'sonata4',
                    'security' => [
                        'attributes' => [
                            'list' => 'ROLE_ADMIN',
                            'view' => 'ROLE_ADMIN',
                            'traces' => 'ROLE_SUPERADMIN',
                            'logs' => 'ROLE_SUPERADMIN',
                            'stop' => 'ROLE_SUPERADMIN',
                        ],
                    ],
                ],
            ],
            null,
            function (Definition $templating) {
                self::assertSame(SonataAdminTemplating::class, $templating->getClass());
                self::assertEquals(
                    [new Reference('sonata.admin.global_template_registry'), '@YokaiBatch/sonata4'],
                    $templating->getArguments(),
                );
            },
            [
                'list' => 'ROLE_ADMIN',
                'view' => 'ROLE_ADMIN',
                'traces' => 'ROLE_SUPERADMIN',
                'logs' => 'ROLE_SUPERADMIN',
                'stop' => 'ROLE_SUPERADMIN',
            ],
        ];
    }

    #[DataProvider('parameters')]
    public function testParameters(array $config, array|null $global, array|null $perJob): void
    {
        $container = $this->createContainer($config);

        $globalService = $this->getDefinition($container, 'yokai_batch.job_execution_parameters_builder.global');
        if ($global !== null) {
            self::assertNotNull($globalService);
            self::assertSame(StaticJobExecutionParametersBuilder::class, $globalService->getClass());
            self::assertTrue($globalService->hasTag('yokai_batch.job_execution_parameters_builder'));
            self::assertSame($global, $globalService->getArgument('$parameters'));
        } else {
            self::assertNull($globalService);
        }
        $perJobService = $this->getDefinition($container, 'yokai_batch.job_execution_parameters_builder.per_job');
        if ($perJob !== null) {
            self::assertNotNull($perJobService);
            self::assertSame(PerJobJobExecutionParametersBuilder::class, $perJobService->getClass());
            self::assertTrue($perJobService->hasTag('yokai_batch.job_execution_parameters_builder'));
            self::assertSame($perJob, $perJobService->getArgument('$perJobParameters'));
        } else {
            self::assertNull($perJobService);
        }
        $defaultService = $this->getDefinition($container, JobExecutionParametersBuilderInterface::class);
        self::assertNotNull($defaultService);
        self::assertSame(ChainJobExecutionParametersBuilder::class, $defaultService->getClass());
        $defaultServiceBuilders = $defaultService->getArgument(0);
        self::assertInstanceOf(TaggedIteratorArgument::class, $defaultServiceBuilders);
        /** @var TaggedIteratorArgument $defaultServiceBuilders */
        self::assertSame('yokai_batch.job_execution_parameters_builder', $defaultServiceBuilders->getTag());
    }

    public static function parameters(): \Generator
    {
        yield 'Global parameters' => [
            ['parameters' => ['global' => ['global' => true]]],
            ['global' => true],
            null,
        ];
        yield 'Per job parameters' => [
            ['parameters' => ['per_job' => ['job.foo' => ['foo' => true], 'job.bar' => ['bar' => true]]]],
            null,
            ['job.foo' => ['foo' => true], 'job.bar' => ['bar' => true]],
        ];
        yield 'Global AND per job parameters' => [
            ['parameters' => [
                'global' => ['global' => true],
                'per_job' => ['job.foo' => ['foo' => true], 'job.bar' => ['bar' => true]],
            ]],
            ['global' => true],
            ['job.foo' => ['foo' => true], 'job.bar' => ['bar' => true]],
        ];
    }

    #[DataProvider('errors')]
    public function testErrors(array $config, Exception $error, \Closure|null $packageChecker = null): void
    {
        $this->expectExceptionObject($error);
        $this->createContainer($config, packageChecker: $packageChecker);
    }

    public static function errors(): \Generator
    {
        yield 'Templating : Unknown shortcut' => [
            ['ui' => ['enabled' => true, 'templating' => 'unknown']],
            new \InvalidArgumentException(
                'Unknown templating shortcut "unknown", expected one of "bootstrap5", "sonata4".',
            ),
        ];
        yield 'Templating : Removed "bootstrap4" shortcut' => [
            ['ui' => ['enabled' => true, 'templating' => 'bootstrap4']],
            new \InvalidArgumentException(
                'The "bootstrap4" templating was removed in 1.0: use "bootstrap5",'
                . ' or copy the templates into your application (see UPGRADE-1.0.md).',
            ),
        ];
        yield 'Templating : Renamed "sonata" shortcut' => [
            ['ui' => ['enabled' => true, 'templating' => 'sonata']],
            new \InvalidArgumentException(
                'The "sonata" templating was renamed "sonata4" in 1.0 (see UPGRADE-1.0.md).',
            ),
        ];
        foreach (['@YokaiBatch/bootstrap4', '@YokaiBatch/bootstrap4/'] as $prefix) {
            yield 'Templating : Removed "' . $prefix . '" prefix' => [
                ['ui' => ['enabled' => true, 'templating' => ['prefix' => $prefix, 'base_template' => 'admin.html.twig']]],
                new \InvalidArgumentException(
                    'The "@YokaiBatch/bootstrap4" templates were removed in 1.0: use "@YokaiBatch/bootstrap5",'
                    . ' or copy the templates into your application (see UPGRADE-1.0.md).',
                ),
            ];
        }
        foreach (['@YokaiBatch/sonata', '@YokaiBatch/sonata/'] as $prefix) {
            yield 'Templating : Moved "' . $prefix . '" prefix' => [
                ['ui' => ['enabled' => true, 'templating' => ['prefix' => $prefix]]],
                new \InvalidArgumentException(
                    'The "@YokaiBatch/sonata" templates were moved to "@YokaiBatch/sonata4" in 1.0:'
                    . ' use the "sonata4" templating (see UPGRADE-1.0.md).',
                ),
            ];
        }
        yield 'Templating : Not configured' => [
            ['ui' => ['enabled' => true, 'templating' => []]],
            new \InvalidArgumentException('You must either configure "service" or "prefix".'),
        ];
        yield 'Templating : Both configured' => [
            ['ui' => ['enabled' => true, 'templating' => ['service' => 'service.id', 'prefix' => 'prefix/']]],
            new \InvalidArgumentException('You cannot configure "service" and "prefix" at the same time.'),
        ];
        yield 'Job Launcher : Empty DSN' => [
            ['launcher' => ['default' => 'invalid', 'launchers' => ['invalid' => '']]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.launcher.launchers.invalid": Invalid job launcher DSN.',
            ),
        ];
        yield 'Job Launcher : Invalid DSN' => [
            ['launcher' => ['default' => 'invalid', 'launchers' => ['invalid' => 'not a DSN']]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.launcher.launchers.invalid": Invalid job launcher DSN.',
            ),
        ];
        yield 'Job Launcher : Unregistered launcher' => [
            ['launcher' => ['default' => 'unknown', 'launchers' => ['simple' => 'simple://simple']]],
            new LogicException(
                'Default job launcher "unknown" was not registered in launchers config. Available launchers are ["simple"].',
            ),
        ];
        yield 'Job Launcher : Unsupported launcher type' => [
            ['launcher' => ['default' => 'invalid', 'launchers' => ['invalid' => 'unknown://unknown']]],
            new LogicException('Unsupported job launcher type "unknown".'),
        ];
        yield 'Logging : Service type without service id' => [
            ['logging' => ['type' => 'service']],
            new LogicException('Cannot configure service logging: provide a service to use.'),
        ];
        yield 'Logging : Stream type without monolog installed' => [
            ['logging' => ['type' => 'stream']],
            new LogicException('Cannot configure stream logging: install "yokai/batch-monolog" first.'),
            static fn(string $package): bool => false,
        ];
        yield 'Logging : Stream with no chars per directory' => [
            ['logging' => ['type' => 'stream', 'stream' => ['sub_directories' => 2, 'chars_per_directory' => 0]]],
            new InvalidConfigurationException(
                'The value 0 is too small for path "yokai_batch.logging.stream.chars_per_directory". Should be greater than or equal to 1',
            ),
        ];
        yield 'Logging : Stream subdirectories longer than the hash' => [
            ['logging' => ['type' => 'stream', 'stream' => ['sub_directories' => 5, 'chars_per_directory' => 7]]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.logging.stream": "sub_directories" * "chars_per_directory" must not exceed 32.',
            ),
        ];
        yield 'Per job parameters value must be an array' => [
            ['parameters' => ['per_job' => ['job.foo' => 'string']]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.parameters.per_job.job.foo": Should be an array<string, mixed>.',
            ),
        ];
        yield 'Warnings : rank must be a positive integer' => [
            ['warnings' => ['thresholds' => [0 => 'full']]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.warnings.thresholds": The rank of a threshold must be a positive integer, got "0".',
            ),
        ];
        yield 'Warnings : rank must be an integer' => [
            ['warnings' => ['traces' => ['full' => 'full']]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.warnings.traces": The rank of a threshold must be a positive integer, got "full".',
            ),
        ];
        yield 'Warnings : unknown detail' => [
            ['warnings' => ['thresholds' => [10 => 'all']]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.warnings.thresholds": The detail of a threshold must be one of "full", "reduced", "none", got "all".',
            ),
        ];
        yield 'Warnings : thresholds must be a map' => [
            ['warnings' => ['thresholds' => 'full']],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.warnings.thresholds": Should be a map of rank => detail.',
            ),
        ];
        yield 'Warnings : service and thresholds' => [
            ['warnings' => ['service' => 'app.policy', 'thresholds' => [10 => 'full']]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.warnings": Configure either a "service", or "thresholds" and "traces".',
            ),
        ];
        yield 'Warnings : only thresholds for a job, with a global service' => [
            ['warnings' => ['service' => 'app.policy', 'jobs' => ['import' => ['thresholds' => [10 => 'full']]]]],
            new LogicException(
                'Cannot configure the warnings of job "import": with a global "service", configure a "service", or both "thresholds" and "traces" for this job.',
            ),
        ];
        yield 'Warnings : service and traces for a job' => [
            ['warnings' => ['jobs' => ['import' => ['service' => 'app.policy', 'traces' => [10 => 'full']]]]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.warnings.jobs.import": Configure either a "service", or "thresholds" and "traces".',
            ),
        ];
        yield 'Progress : negative interval' => [
            ['progress' => ['interval' => -1]],
            new InvalidConfigurationException(
                'The value -1 is too small for path "yokai_batch.progress.interval". Should be greater than or equal to 0',
            ),
        ];
        yield 'Progress : negative interval for a job' => [
            ['progress' => ['jobs' => ['import' => -0.5]]],
            new InvalidConfigurationException(
                'The value -0.5 is too small for path "yokai_batch.progress.jobs.import". Should be greater than or equal to 0',
            ),
        ];
        yield 'Progress : infinite interval' => [
            ['progress' => ['interval' => \INF]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.progress.interval": The interval must be a finite number of seconds.',
            ),
        ];
        yield 'Progress : infinite interval for a job' => [
            ['progress' => ['jobs' => ['import' => \INF]]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.progress.jobs.import": The interval must be a finite number of seconds.',
            ),
        ];
        yield 'Progress : interval for a job is not a number' => [
            ['progress' => ['jobs' => ['import' => \NAN]]],
            new InvalidConfigurationException(
                'The value NAN is not allowed for path "yokai_batch.progress.jobs.import". Should be a number',
            ),
        ];
        yield 'Progress : interval must be a number' => [
            ['progress' => ['interval' => 'often']],
            new InvalidConfigurationException(
                'Invalid type for path "yokai_batch.progress.interval". Expected "float", but got "string".',
            ),
        ];
        yield 'Stale executions : default threshold is not a duration' => [
            ['stale_executions' => ['default_threshold' => 'soon']],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.stale_executions.default_threshold": The threshold must be a positive relative duration, like "2 hours", got "soon".',
            ),
        ];
        yield 'Stale executions : threshold of a job is not positive' => [
            ['stale_executions' => ['jobs' => ['import' => '1 hour ago']]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.stale_executions.jobs.import": The threshold must be a positive relative duration, like "2 hours", got "1 hour ago".',
            ),
        ];
        yield 'Stale executions : weekdays cannot be subtracted' => [
            ['stale_executions' => ['default_threshold' => '1 week 2 weekdays']],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.stale_executions.default_threshold": The threshold must be a positive relative duration, like "2 hours", got "1 week 2 weekdays".',
            ),
        ];
        yield 'Stale executions : threshold must be a string' => [
            ['stale_executions' => ['jobs' => ['import' => 3600]]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.stale_executions.jobs.import": The threshold must be a positive relative duration, like "2 hours", got 3600.',
            ),
        ];
        yield 'Per job parameters value must be a string indexed array' => [
            ['parameters' => ['per_job' => ['job.foo' => [1, 2, 3]]]],
            new InvalidConfigurationException(
                'Invalid configuration for path "yokai_batch.parameters.per_job.job.foo": Should be an array<string, mixed>.',
            ),
        ];
    }

    #[DataProvider('id')]
    public function testId(array $config, string $idGenerator): void
    {
        $container = $this->createContainer($config);

        $idGeneratorDefinition = $this->getDefinition($container, JobExecutionIdGeneratorInterface::class);
        self::assertSame($idGenerator, $idGeneratorDefinition->getClass());
    }

    public static function id(): \Generator
    {
        yield 'Default config' => [
            [],
            UniqidJobExecutionIdGenerator::class,
        ];
        yield 'Explicit uniqid' => [
            ['id' => 'uniqid'],
            UniqidJobExecutionIdGenerator::class,
        ];
        yield 'Symfony random based UUID' => [
            ['id' => 'symfony.uuid.random'],
            RandomBasedUuidJobExecutionIdGenerator::class,
        ];
        yield 'Symfony time based UUID' => [
            ['id' => 'symfony.uuid.time'],
            TimeBasedUuidJobExecutionIdGenerator::class,
        ];
        yield 'Symfony ULID' => [
            ['id' => 'symfony.ulid'],
            UlidJobExecutionIdGenerator::class,
        ];
    }

    #[DataProvider('logging')]
    public function testLogging(
        array $config,
        \Closure|null $configure,
        string $expectedClass,
        \Closure|null $assert = null,
    ): void {
        $container = $this->createContainer($config, $configure);

        $definition = $this->getDefinition($container, JobExecutionLoggerFactoryInterface::class);
        self::assertNotNull($definition);
        self::assertSame($expectedClass, $definition->getClass());

        if ($assert !== null) {
            $assert($container->findDefinition(JobExecutionLoggerFactoryInterface::class));
        }
    }

    public static function logging(): \Generator
    {
        yield 'Default config' => [
            [],
            null,
            InMemoryJobExecutionLoggerFactory::class,
            function (Definition $definition) {
                [$clock] = $definition->getArguments();
                self::assertInstanceOf(Reference::class, $clock);
                self::assertSame(ConfigureClockPass::CLOCK, (string)$clock);
            },
        ];
        yield 'Memory explicit' => [
            ['logging' => ['type' => 'memory']],
            null,
            InMemoryJobExecutionLoggerFactory::class,
        ];
        yield 'Null' => [
            ['logging' => ['type' => 'null']],
            null,
            NullJobExecutionLoggerFactory::class,
        ];
        yield 'Stream default directory' => [
            ['logging' => ['type' => 'stream']],
            null,
            StreamJobExecutionLoggerFactory::class,
            function (Definition $definition) {
                [$directory, $clock, , , $subDirectories, $charsPerDirectory] = $definition->getArguments();
                self::assertSame('%kernel.logs_dir%/batch', $directory);
                self::assertInstanceOf(Reference::class, $clock);
                self::assertSame(ConfigureClockPass::CLOCK, (string)$clock);
                self::assertSame(0, $subDirectories);
                self::assertSame(2, $charsPerDirectory);
            },
        ];
        yield 'Stream custom directory' => [
            ['logging' => ['type' => 'stream', 'stream' => ['directory' => '/custom/logs']]],
            null,
            StreamJobExecutionLoggerFactory::class,
            function (Definition $definition) {
                [$directory] = $definition->getArguments();
                self::assertSame('/custom/logs', $directory);
            },
        ];
        yield 'Stream with subdirectories' => [
            ['logging' => ['type' => 'stream', 'stream' => ['directory' => '/tmp', 'sub_directories' => 2, 'chars_per_directory' => 3]]],
            null,
            StreamJobExecutionLoggerFactory::class,
            function (Definition $definition) {
                [, , , , $subDirectories, $charsPerDirectory] = $definition->getArguments();
                self::assertSame(2, $subDirectories);
                self::assertSame(3, $charsPerDirectory);
            },
        ];
        yield 'Stream with processors' => [
            ['logging' => ['type' => 'stream', 'stream' => ['processors' => ['my.processor']]]],
            fn(ContainerBuilder $container) => $container->register('my.processor'),
            StreamJobExecutionLoggerFactory::class,
            function (Definition $definition) {
                [, , $processors] = $definition->getArguments();
                self::assertCount(1, $processors);
                self::assertInstanceOf(Reference::class, $processors[0]);
                self::assertSame('my.processor', (string)$processors[0]);
            },
        ];
        yield 'Stream with formatter' => [
            ['logging' => ['type' => 'stream', 'stream' => ['formatter' => 'my.formatter']]],
            fn(ContainerBuilder $container) => $container->register('my.formatter'),
            StreamJobExecutionLoggerFactory::class,
            function (Definition $definition) {
                [, , , $formatter] = $definition->getArguments();
                self::assertInstanceOf(Reference::class, $formatter);
                self::assertSame('my.formatter', (string)$formatter);
            },
        ];
        yield 'Custom service' => [
            ['logging' => ['type' => 'service', 'service' => NullJobExecutionLoggerFactory::class]],
            fn(ContainerBuilder $container) => $container->register(NullJobExecutionLoggerFactory::class),
            NullJobExecutionLoggerFactory::class,
        ];
    }

    public function testJobAttribute(): void
    {
        $container = $this->createContainer(
            ['ui' => ['enabled' => true]],
            function (ContainerBuilder $container): void {
                $container->register(DummyJobWithName::class, DummyJobWithName::class)
                    ->setAutoconfigured(true);
                $container->register(DummyJobWithoutName::class, DummyJobWithoutName::class)
                    ->setAutoconfigured(true);
                $container->register(DummyJob::class, DummyJob::class)
                    ->setAutoconfigured(true);
            },
        );

        self::assertArrayHasKey(AsJob::class, $container->getAttributeAutoconfigurators());
        self::assertSame(
            [['job' => DummyJobWithName::NAME, 'attribute' => true]],
            $container->getDefinition(DummyJobWithName::class)->getTag('yokai_batch.job'),
        );
        self::assertSame(
            [[]],
            $container->getDefinition(DummyJobWithoutName::class)->getTag('yokai_batch.job'),
        );
        self::assertSame([], $container->getDefinition(DummyJob::class)->getTag('yokai_batch.job'));
        self::assertSame(
            [DummyJobWithName::NAME, DummyJobWithoutName::class, FailStaleJobExecutionsJob::JOB_NAME],
            $container->getDefinition(JobFilterType::class)->getArgument('$jobs'),
        );
    }

    public function testJobAttributeWithEveryJobAutoconfigured(): void
    {
        $container = $this->createContainer(
            ['ui' => ['enabled' => true]],
            function (ContainerBuilder $container): void {
                $container->registerForAutoconfiguration(JobInterface::class)
                    ->addTag('yokai_batch.job');
                $container->register(DummyJobWithName::class, DummyJobWithName::class)
                    ->setAutoconfigured(true);
                $container->register(DummyJobWithoutName::class, DummyJobWithoutName::class)
                    ->setAutoconfigured(true);
                $container->register(DummyJob::class, DummyJob::class)
                    ->setAutoconfigured(true);
            },
        );

        self::assertSame(
            [DummyJobWithName::NAME, DummyJobWithoutName::class, DummyJob::class, FailStaleJobExecutionsJob::JOB_NAME],
            $container->getDefinition(JobFilterType::class)->getArgument('$jobs'),
        );
    }

    public function testJobAttributeWithManualTag(): void
    {
        $container = $this->createContainer(
            ['ui' => ['enabled' => true]],
            function (ContainerBuilder $container): void {
                $container->register(DummyJobWithName::class, DummyJobWithName::class)
                    ->setAutoconfigured(true);
                $container->register('job.with.manual.tag', DummyJobWithName::class)
                    ->setAutoconfigured(true)
                    ->addTag('yokai_batch.job', ['job' => 'manual.name']);
            },
        );

        self::assertSame(
            [DummyJobWithName::NAME, 'manual.name', FailStaleJobExecutionsJob::JOB_NAME],
            $container->getDefinition(JobFilterType::class)->getArgument('$jobs'),
        );
    }

    #[DataProvider('warnings')]
    public function testWarnings(array $config, \Closure $assertDefault, array $assertPerJob): void
    {
        $container = $this->createContainer($config, function (ContainerBuilder $container): void {
            $container->register('app.policy');
            $container->register('app.other_policy');
        });

        $factory = $container->getDefinition(JobExecutionFactory::class);
        $assertDefault($factory->getArgument('$warningPolicy'));
        $perJob = $factory->getArgument('$warningPolicies');
        self::assertSame(\array_keys($assertPerJob), \array_keys($perJob));
        foreach ($assertPerJob as $jobName => $assert) {
            $assert($perJob[$jobName]);
        }
    }

    public static function warnings(): \Generator
    {
        $tiered = fn(array $warnings, array $traces) => function (Definition $definition) use ($warnings, $traces) {
            self::assertSame(TieredWarningPolicy::class, $definition->getClass());
            self::assertSame([$warnings, $traces], $definition->getArguments());
        };
        $service = fn(string $id) => function (Reference $reference) use ($id) {
            self::assertSame($id, (string)$reference);
        };

        yield 'Default config' => [
            [],
            $tiered(TieredWarningPolicy::DEFAULT_WARNINGS, TieredWarningPolicy::DEFAULT_TRACES),
            [],
        ];
        yield 'Thresholds' => [
            ['warnings' => ['thresholds' => [100 => 'full', '1000' => 'reduced']]],
            $tiered([100 => Detail::Full, 1000 => Detail::Reduced], TieredWarningPolicy::DEFAULT_TRACES),
            [],
        ];
        yield 'Explicit null' => [
            ['warnings' => ['thresholds' => null, 'traces' => null, 'service' => null]],
            $tiered(TieredWarningPolicy::DEFAULT_WARNINGS, TieredWarningPolicy::DEFAULT_TRACES),
            [],
        ];
        yield 'Traces' => [
            ['warnings' => ['traces' => [5 => 'reduced']]],
            $tiered(TieredWarningPolicy::DEFAULT_WARNINGS, [5 => Detail::Reduced]),
            [],
        ];
        yield 'Only counted' => [
            ['warnings' => ['thresholds' => [], 'traces' => []]],
            $tiered([], []),
            [],
        ];
        yield 'Service' => [
            ['warnings' => ['service' => 'app.policy']],
            $service('app.policy'),
            [],
        ];
        yield 'Per job' => [
            [
                'warnings' => [
                    'thresholds' => [10 => 'full'],
                    'jobs' => [
                        'import.products' => ['traces' => [1 => 'full']],
                        'export_orders' => ['thresholds' => [20 => 'none']],
                        'import.users' => ['service' => 'app.policy'],
                        'import.inherit' => [],
                    ],
                ],
            ],
            $tiered([10 => Detail::Full], TieredWarningPolicy::DEFAULT_TRACES),
            [
                'import.products' => $tiered([10 => Detail::Full], [1 => Detail::Full]),
                'export_orders' => $tiered([20 => Detail::None], TieredWarningPolicy::DEFAULT_TRACES),
                'import.users' => $service('app.policy'),
                'import.inherit' => $tiered([10 => Detail::Full], TieredWarningPolicy::DEFAULT_TRACES),
            ],
        ];
        yield 'Per job, with a global service' => [
            [
                'warnings' => [
                    'service' => 'app.policy',
                    'jobs' => [
                        'import.inherit' => [],
                        'import.products' => ['thresholds' => [10 => 'full'], 'traces' => [1 => 'full']],
                        'import.users' => ['service' => 'app.other_policy'],
                    ],
                ],
            ],
            $service('app.policy'),
            [
                'import.inherit' => $service('app.policy'),
                'import.products' => $tiered([10 => Detail::Full], [1 => Detail::Full]),
                'import.users' => $service('app.other_policy'),
            ],
        ];
    }

    #[DataProvider('progress')]
    public function testProgress(array $config, int|float $interval, array $intervals): void
    {
        $container = $this->createContainer($config);

        $ticker = $container->getDefinition(JobExecutionTicker::class);
        self::assertSame(JobExecutionTicker::class, $ticker->getClass());
        self::assertSame(JobExecutionStorageInterface::class, (string)$ticker->getArgument(0));
        self::assertSame(ConfigureClockPass::CLOCK, (string)$ticker->getArgument(1));
        self::assertSame($interval, $ticker->getArgument('$defaultInterval'));
        self::assertSame($intervals, $ticker->getArgument('$intervals'));
    }

    public static function progress(): \Generator
    {
        yield 'Default config' => [
            [],
            JobExecutionTicker::DEFAULT_INTERVAL,
            [],
        ];
        yield 'Interval' => [
            ['progress' => ['interval' => 30]],
            30,
            [],
        ];
        yield 'Store on each call' => [
            ['progress' => ['interval' => 0]],
            0,
            [],
        ];
        yield 'Per job' => [
            ['progress' => ['interval' => 0.5, 'jobs' => ['import.products' => 60, 'export_orders' => 0]]],
            0.5,
            ['import.products' => 60, 'export_orders' => 0],
        ];
    }

    #[DataProvider('staleExecutions')]
    public function testStaleExecutions(array $config, string $default, array $thresholds): void
    {
        $container = $this->createContainer($config);

        $job = $container->getDefinition(FailStaleJobExecutionsJob::class);
        self::assertSame(FailStaleJobExecutionsJob::class, $job->getClass());
        self::assertSame(QueryableJobExecutionStorageInterface::class, (string)$job->getArgument(0));
        self::assertSame(ConfigureClockPass::CLOCK, (string)$job->getArgument(1));
        self::assertSame($default, $job->getArgument('$defaultThreshold'));
        self::assertSame($thresholds, $job->getArgument('$thresholds'));
        self::assertSame([['job' => FailStaleJobExecutionsJob::JOB_NAME]], $job->getTag('yokai_batch.job'));
    }

    public static function staleExecutions(): \Generator
    {
        yield 'Default config' => [
            [],
            FailStaleJobExecutionsJob::DEFAULT_THRESHOLD,
            [],
        ];
        yield 'Default threshold' => [
            ['stale_executions' => ['default_threshold' => '30 minutes']],
            '30 minutes',
            [],
        ];
        yield 'Per job' => [
            ['stale_executions' => ['jobs' => ['import.products' => '3 hours', 'export_orders' => '10 minutes']]],
            FailStaleJobExecutionsJob::DEFAULT_THRESHOLD,
            ['import.products' => '3 hours', 'export_orders' => '10 minutes'],
        ];
    }

    private function createContainer(
        array $config,
        \Closure|null $configure = null,
        \Closure|null $packageChecker = null,
    ): ContainerBuilder {
        $container = new ContainerBuilder();
        if ($configure !== null) {
            $configure($container);
        }
        $bundle = new YokaiBatchBundle();
        $extension = $packageChecker !== null
            ? new YokaiBatchExtension($packageChecker)
            : $bundle->getContainerExtension();
        \assert($extension instanceof YokaiBatchExtension);
        $container->registerExtension($extension);
        $container->loadFromExtension('yokai_batch', $config);

        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $bundle->build($container);
        $container->compile();

        return $container;
    }

    private function getDefinition(ContainerBuilder $container, string $id): Definition|null
    {
        try {
            return $container->findDefinition($id);
        } catch (ServiceNotFoundException) {
            return null;
        }
    }
}
