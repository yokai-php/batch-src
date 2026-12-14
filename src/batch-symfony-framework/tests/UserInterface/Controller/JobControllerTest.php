<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Symfony\Framework\UserInterface\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\LogicalAnd;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\RoutingExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Test\Constraint as DomCrawlerConstraint;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Extension\HttpFoundation\Type\FormTypeHttpFoundationExtension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Test\Constraint as ResponseConstraint;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Controller\JobController;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Form\JobFilterType;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\JobSecurity;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\PaginationConfiguration;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\ConfigurableTemplating;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\TemplatingInterface;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\TwigExtension;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Failure;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\JobExecution;
use Yokai\Batch\JobParameters;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\TieredWarningPolicy;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;
use Yokai\Batch\Storage\JobExecutionOverview;
use Yokai\Batch\Storage\Query;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Summary;
use Yokai\Batch\Warning;

final class JobControllerTest extends TestCase
{
    private const STORAGE_DIR = ARTIFACT_DIR . '/job-controller-jobs';

    private static FilesystemJobExecutionStorage $storage;

    public static function setUpBeforeClass(): void
    {
        self::$storage = new FilesystemJobExecutionStorage(
            new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock())),
            new InMemoryJobExecutionLoggerFactory(new SystemClock()),
            self::STORAGE_DIR,
        );
    }

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::STORAGE_DIR);
    }

    #[DataProvider('list')]
    public function testList(
        \Closure $fixtures,
        Request $request,
        FormFactoryInterface|null $formFactory,
        JobSecurity $security,
        TemplatingInterface $templating,
        int $expectedStatus,
        int $expectedCountExecutions = 0,
        int $expectedCountPages = 0,
    ): void {
        $fixtures();

        $response = $this->response(
            fn(JobController $controller) => $controller->list($request),
            $formFactory,
            $security,
            $templating,
        );

        self::assertResponseStatusCodeSame($response, $expectedStatus);
        if ($expectedStatus === Response::HTTP_OK) {
            $page = new Crawler((string)$response->getContent());
            self::assertCount($expectedCountExecutions, $page->filter('.job-list > tbody > tr'));
            self::assertCount($expectedCountPages, $page->filter('.pagination a[href]'));
            // the filter form is rendered with the theme chosen by the template, not the application default theme
            self::assertCount($formFactory === null ? 0 : 2, $page->filter('form select.form-select'));
        }
    }

    public static function list(): \Generator
    {
        foreach (self::formFactories() as $formFactory) {
            foreach (self::securities() as [$security, $granted]) {
                $status = $granted ? Response::HTTP_OK : Response::HTTP_FORBIDDEN;
                foreach (self::templatings() as $templating) {
                    yield [
                        fn() => self::fixtures(30),
                        Request::create('/jobs'),
                        $formFactory,
                        $security,
                        $templating,
                        $status,
                        20,
                        3,
                    ];
                    yield [
                        fn() => self::fixtures(30),
                        Request::create('/jobs?sort=end_asc'),
                        $formFactory,
                        $security,
                        $templating,
                        $status,
                        20,
                        3,
                    ];
                    yield [
                        fn() => null,
                        Request::create('/jobs?sort=unknown'),
                        $formFactory,
                        $security,
                        $templating,
                        $granted ? Response::HTTP_BAD_REQUEST : $status,
                    ];
                    yield [
                        fn() => self::fixtures(30),
                        Request::create('/jobs?page=2'),
                        $formFactory,
                        $security,
                        $templating,
                        $status,
                        10,
                        3,
                    ];

                    // filtering is only possible when symfony/form is installed
                    if ($formFactory !== null) {
                        yield [
                            function () {
                                self::fixtures(10, ['jobName' => 'export']);
                                self::fixtures(10, ['jobName' => 'import']);
                            },
                            Request::create('/jobs?filter[jobs][]=export'),
                            $formFactory,
                            $security,
                            $templating,
                            $status,
                            10,
                            0,
                        ];
                        yield [
                            function () {
                                self::fixtures(6, ['status' => BatchStatus::Pending]);
                                self::fixtures(4, ['status' => BatchStatus::Running]);
                                self::fixtures(10, ['status' => BatchStatus::Completed]);
                            },
                            Request::create('/jobs?filter[statuses][]=1'),
                            $formFactory,
                            $security,
                            $templating,
                            $status,
                            6,
                            0,
                        ];
                        yield [
                            function () {
                                self::fixtures(30, ['jobName' => 'export', 'status' => BatchStatus::Pending]);
                                self::fixtures(5, ['jobName' => 'import']);
                                self::fixtures(5, ['status' => BatchStatus::Completed]);
                            },
                            Request::create('/jobs?filter[jobs][]=export&filter[statuses][]=1&page=2'),
                            $formFactory,
                            $security,
                            $templating,
                            $status,
                            10,
                            3,
                        ];
                    }
                }
            }
        }
    }

    #[DataProvider('view')]
    public function testView(
        \Closure $fixtures,
        string $job,
        string $id,
        string|null $path,
        JobSecurity $security,
        TemplatingInterface $templating,
        int $expectedStatus,
        array $expected = [],
    ): void {
        $fixtures();

        $response = $this->response(
            fn(JobController $controller) => $controller->view($job, $id, $path),
            null,
            $security,
            $templating,
        );

        self::assertResponseStatusCodeSame($response, $expectedStatus);
        if ($expectedStatus === Response::HTTP_OK) {
            $page = new Crawler((string)$response->getContent());
            foreach ($expected as $value) {
                self::assertSelectorTextContains($page, '.job-show', $value);
            }
        }
    }

    public static function view(): \Generator
    {
        foreach (self::securities() as [$security, $granted]) {
            $status = $granted ? Response::HTTP_OK : Response::HTTP_FORBIDDEN;
            foreach (self::templatings() as $templating) {
                $jobWithChildrenFixtures = function () {
                    $exportExecution = JobExecution::createRoot(
                        '64edbe399b58e',
                        'export',
                        new NullJobExecutionLogger(),
                        BatchStatus::Completed,
                        new JobParameters(['type' => 'complete']),
                        new Summary(['count' => 156]),
                    );
                    $exportExecution->addWarning(
                        new Warning('Skipped suspicious record', [], ['suspicious_record' => 2]),
                    );
                    $exportExecution->addFailure(new Failure('RuntimeException', 'Missing record #2', 0));
                    $exportExecution->setStartTime(new \DateTimeImmutable('2021-01-01 10:00'));
                    $exportExecution->setEndTime(new \DateTimeImmutable('2021-01-01 11:00'));
                    $exportExecution->addChildExecution(
                        JobExecution::createChild(
                            $exportExecution,
                            'download',
                            BatchStatus::Completed,
                        ),
                    );
                    $exportExecution->addChildExecution(
                        JobExecution::createChild(
                            $exportExecution,
                            'transform',
                            BatchStatus::Running,
                        ),
                    );
                    $exportExecution->addChildExecution(
                        JobExecution::createChild(
                            $exportExecution,
                            'upload',
                            BatchStatus::Pending,
                        ),
                    );
                    self::$storage->store($exportExecution);
                };
                yield [
                    $jobWithChildrenFixtures,
                    'export',
                    '64edbe399b58e',
                    null,
                    $security,
                    $templating,
                    $status,
                    [
                        'Execution ID 64edbe399b58e',
                        'Job name job.job_name.export',
                        'Status Completed',
                        'Start time January 1, 2021 10:00',
                        'End time January 1, 2021 11:00',
                        '"type": "complete"',
                        '"count": 156',
                        'Skipped suspicious record',
                        '"suspicious_record": 2',
                        'RuntimeException',
                        'Missing record #2',
                    ],
                ];
                yield [
                    $jobWithChildrenFixtures,
                    'export',
                    '64edbe399b58e',
                    'transform',
                    $security,
                    $templating,
                    $status,
                    [
                        'Execution ID 64edbe399b58e',
                        'Job name job.job_name.transform',
                        'Status Running',
                    ],
                ];
                yield [
                    $jobWithChildrenFixtures,
                    'export',
                    '64edbe399b58e',
                    'unknown.children',
                    $security,
                    $templating,
                    $status === Response::HTTP_OK ? Response::HTTP_NOT_FOUND : $status,
                ];
                yield [
                    function () {
                        $importExecution = JobExecution::createRoot(
                            '64edbe399b58f',
                            'import',
                            new NullJobExecutionLogger(),
                            BatchStatus::Completed,
                            warningPolicy: new TieredWarningPolicy([1 => Detail::Full], []),
                        );
                        $importExecution->addWarning(new Warning('Skipped invalid record', [], ['itemIndex' => 7]));
                        $importExecution->addWarning(new Warning('Skipped invalid record', [], ['itemIndex' => 8]));
                        $importExecution->addWarning(new Warning('Skipped invalid record', [], ['itemIndex' => 9]));
                        self::$storage->store($importExecution);
                    },
                    'import',
                    '64edbe399b58f',
                    null,
                    $security,
                    $templating,
                    $status,
                    [
                        'Skipped invalid record',
                        '"itemIndex": 7',
                        '2 more warnings were counted, without detail.',
                    ],
                ];
                yield [
                    function () {
                        $importExecution = JobExecution::createRoot(
                            '64edbe399b590',
                            'import',
                            new NullJobExecutionLogger(),
                            BatchStatus::Completed,
                            warningPolicy: new TieredWarningPolicy([], []),
                        );
                        $importExecution->addWarning(new Warning('Skipped invalid record', [], ['itemIndex' => 7]));
                        self::$storage->store($importExecution);
                    },
                    'import',
                    '64edbe399b590',
                    null,
                    $security,
                    $templating,
                    $status,
                    [
                        '"warnings": 1',
                        'One more warning was counted, without detail.',
                    ],
                ];
                yield [
                    fn() => null,
                    'job.unknown',
                    'unknown_id',
                    null,
                    $security,
                    $templating,
                    Response::HTTP_NOT_FOUND,
                ];
            }
        }
    }

    public function testBootstrap5Markup(): void
    {
        self::fixtures(50);
        $execution = JobExecution::createRoot(
            '64edbe399b58e',
            'export',
            new NullJobExecutionLogger(),
            BatchStatus::Failed,
        );
        $execution->addWarning(new Warning('Skipped suspicious record'));
        $execution->addFailure(new Failure('RuntimeException', 'Missing record #2', 0));
        $execution->addChildExecution(JobExecution::createChild($execution, 'download', BatchStatus::Completed));
        self::$storage->store($execution);

        [$security] = \iterator_to_array(self::securities(), false)[0];
        $templating = new ConfigurableTemplating('@YokaiBatch/bootstrap5', ['base_template' => 'base.html.twig']);

        $list = new Crawler((string)$this->response(
            fn(JobController $controller) => $controller->list(Request::create('/jobs?page=2')),
            null,
            $security,
            $templating,
        )->getContent());
        self::assertCount(2, $list->filter('.pagination .visually-hidden'));
        self::assertCount(0, $list->filter('.sr-only'));
        self::assertGreaterThan(0, $list->filter('.job-list .btn-outline-secondary')->count());
        self::assertGreaterThan(0, $list->filter('.job-list .badge[class*="text-bg-"]')->count());
        self::assertBootstrap4MarkupAbsent($list);

        $show = new Crawler((string)$this->response(
            fn(JobController $controller) => $controller->view('export', '64edbe399b58e', null),
            null,
            $security,
            $templating,
        )->getContent());
        $tabs = $show->filter('.nav-tabs [data-bs-toggle="tab"]');
        self::assertSame(
            ['#general', '#failures', '#warnings', '#children'],
            $tabs->each(fn(Crawler $tab) => $tab->attr('href')),
        );
        foreach (['general', 'failures', 'warnings', 'children'] as $pane) {
            self::assertCount(1, $show->filter('.tab-content > .tab-pane#' . $pane));
        }
        self::assertSame('Failed', \trim($show->filter('.job-show-field-status .badge.text-bg-danger')->text()));
        self::assertCount(2, $show->filter('#children .badge.text-bg-light'));
        self::assertCount(1, $show->filter('#children .btn-outline-secondary'));
        self::assertCount(0, $show->filter('.nav-tabs-custom'));
        self::assertBootstrap4MarkupAbsent($show);
    }

    public function testListShowsOverviews(): void
    {
        $execution = JobExecution::createRoot(
            '64edbe399b58e',
            'export',
            new NullJobExecutionLogger(),
            BatchStatus::Failed,
        );
        $execution->setStartTime(new \DateTimeImmutable('2021-01-01 10:00'));
        $execution->setEndTime(new \DateTimeImmutable('2021-01-01 11:00'));
        $execution->addWarning(new Warning('Skipped suspicious record'));
        $execution->addFailure(new Failure('RuntimeException', 'Missing record #2', 0));
        $execution->addChildExecution(JobExecution::createChild($execution, 'download', BatchStatus::Completed));
        $execution->getLogger()->info('Exported');
        self::$storage->store($execution);

        // the list must not load complete executions
        $storage = new class(self::$storage) implements QueryableJobExecutionStorageInterface {
            public function __construct(private readonly QueryableJobExecutionStorageInterface $decorated)
            {
            }

            public function store(JobExecution $execution): void
            {
                throw new \LogicException('Not expected to be called.');
            }

            public function remove(JobExecution $execution): void
            {
                throw new \LogicException('Not expected to be called.');
            }

            public function retrieve(string $jobName, string $executionId): JobExecution
            {
                throw new \LogicException('Not expected to be called.');
            }

            public function list(string $jobName): iterable
            {
                throw new \LogicException('Not expected to be called.');
            }

            public function query(Query $query): iterable
            {
                throw new \LogicException('Not expected to be called.');
            }

            public function overview(Query $query): iterable
            {
                return $this->decorated->overview($query);
            }

            public function count(Query $query): int
            {
                return $this->decorated->count($query);
            }

            public function purge(Query $query): void
            {
                throw new \LogicException('Not expected to be called.');
            }
        };

        // voters are called with the overview of each execution
        $authorizationChecker = new class implements AuthorizationCheckerInterface {
            /**
             * @var list<array{mixed, mixed}>
             */
            public array $calls = [];

            public function isGranted(
                mixed $attribute,
                mixed $subject = null,
                AccessDecision|null $accessDecision = null,
            ): bool {
                $this->calls[] = [$attribute, $subject];

                return true;
            }
        };
        $security = new JobSecurity(
            $authorizationChecker,
            'JOB_LIST',
            'JOB_VIEW',
            'JOB_TRACES',
            'JOB_LOGS',
            'JOB_STOP',
        );

        $response = $this->controller(
            null,
            $security,
            new ConfigurableTemplating('@YokaiBatch/bootstrap5', ['base_template' => 'base.html.twig']),
            $storage,
        )->list(Request::create('/jobs'));

        self::assertResponseStatusCodeSame($response, Response::HTTP_OK);
        $page = new Crawler((string)$response->getContent());
        $rows = $page->filter('.job-list > tbody > tr');
        self::assertCount(1, $rows);
        self::assertSame(
            ['64edbe399b58e', 'job.job_name.export', 'Failed', 'January 1, 2021 10:00', 'January 1, 2021 11:00'],
            \array_slice($rows->filter('td')->each(fn(Crawler $cell) => \trim($cell->text())), 0, 5),
        );
        self::assertCount(1, $rows->filter('a[href="/jobs/export/64edbe399b58e/logs"]'));

        self::assertSame(['JOB_LIST', null], $authorizationChecker->calls[0]);
        $subjects = [];
        foreach (\array_slice($authorizationChecker->calls, 1) as [$attribute, $subject]) {
            self::assertContains($attribute, ['JOB_VIEW', 'JOB_LOGS']);
            self::assertInstanceOf(JobExecutionOverview::class, $subject);
            $subjects[] = $subject->getJobName() . '/' . $subject->getId();
        }
        self::assertNotEmpty($subjects);
        self::assertSame(['export/64edbe399b58e'], \array_values(\array_unique($subjects)));
    }

    /**
     * @param list<string> $stoppableIds The executions whose page has a stop button.
     */
    #[DataProvider('stopButton')]
    public function testViewStopButton(bool $stoppable, bool $granted, string|null $path, array $stoppableIds): void
    {
        self::stopFixtures();
        foreach (['pending', 'running', 'requested', 'completed', 'failed', 'stopped'] as $id) {
            $response = $this->response(
                fn(JobController $controller) => $controller->view('export', $id, $path),
                null,
                self::security(view: true, stop: $granted),
                new ConfigurableTemplating('@YokaiBatch/bootstrap5', ['base_template' => 'base.html.twig']),
                $stoppable,
            );

            self::assertResponseStatusCodeSame($response, Response::HTTP_OK);
            $page = new Crawler((string)$response->getContent());
            $form = $page->filter('form.job-stop');
            if (\in_array($id, $stoppableIds, true)) {
                self::assertCount(1, $form, $id . ' can be stopped');
                self::assertSame('/jobs/export/' . $id . '/stop', $form->attr('action'));
                self::assertSame('post', $form->attr('method'));
                self::assertSame(
                    'token-yokai_batch.job_stop.export.' . $id,
                    $form->filter('input[name="_token"]')->attr('value'),
                );
            } else {
                self::assertCount(0, $form, $id . ' cannot be stopped');
            }
        }
    }

    public static function stopButton(): \Generator
    {
        yield 'Pending and running executions' => [true, true, null, ['pending', 'running', 'requested']];
        yield 'Not on the page of a child' => [true, true, 'download', []];
        yield 'Not granted' => [true, false, null, []];
        yield 'Storage that does not keep the stop requests, or no CSRF protection' => [false, true, null, []];
    }

    public function testViewStopRequest(): void
    {
        self::stopFixtures();
        foreach (['requested' => true, 'running' => false, 'stopped' => false] as $id => $shown) {
            $response = $this->response(
                fn(JobController $controller) => $controller->view('export', $id),
                null,
                self::security(view: true, stop: true),
                new ConfigurableTemplating('@YokaiBatch/bootstrap5', ['base_template' => 'base.html.twig']),
                true,
            );

            $page = new Crawler((string)$response->getContent());
            if ($shown) {
                self::assertSelectorTextContains($page, '.job-show-field-stopRequestedAt', 'Stop requested at');
                self::assertSelectorTextContains($page, '.job-show-field-stopRequestedAt', 'December 12, 2026 10:00');
            } else {
                self::assertCount(0, $page->filter('.job-show-field-stopRequestedAt'), $id);
            }
        }
    }

    #[DataProvider('stop')]
    public function testStop(
        string $id,
        string $token,
        bool $granted,
        bool $stoppable,
        int $expectedStatus,
        BatchStatus|null $expectedExecutionStatus = null,
        bool $expectedRequest = false,
    ): void {
        self::stopFixtures();
        $request = Request::create('/jobs/export/' . $id . '/stop', 'POST', ['_token' => $token]);

        $response = $this->response(
            fn(JobController $controller) => $controller->stop($request, 'export', $id),
            null,
            self::security(view: true, stop: $granted),
            new ConfigurableTemplating('unused', []),
            $stoppable,
        );

        self::assertSame($expectedStatus, $response->getStatusCode());
        if ($expectedStatus === Response::HTTP_SEE_OTHER) {
            self::assertSame('/jobs/export/' . $id, $response->headers->get('Location'));
        }
        if ($expectedExecutionStatus !== null) {
            self::assertSame($expectedExecutionStatus, self::$storage->retrieve('export', $id)->getStatus());
            self::assertSame($expectedRequest, self::$storage->isStopRequested('export', $id));
        }
    }

    public static function stop(): \Generator
    {
        $token = fn(string $id) => 'token-yokai_batch.job_stop.export.' . $id;

        yield 'Pending: stopped' => [
            'pending',
            $token('pending'),
            true,
            true,
            Response::HTTP_SEE_OTHER,
            BatchStatus::Stopped,
            true,
        ];
        yield 'Running: requested to stop' => [
            'running',
            $token('running'),
            true,
            true,
            Response::HTTP_SEE_OTHER,
            BatchStatus::Running,
            true,
        ];
        yield 'Completed: nothing to stop' => [
            'completed',
            $token('completed'),
            true,
            true,
            Response::HTTP_SEE_OTHER,
            BatchStatus::Completed,
            false,
        ];
        yield 'Invalid CSRF token' => [
            'running',
            $token('pending'),
            true,
            true,
            Response::HTTP_BAD_REQUEST,
            BatchStatus::Running,
            false,
        ];
        yield 'Not granted' => [
            'running',
            $token('running'),
            false,
            true,
            Response::HTTP_FORBIDDEN,
            BatchStatus::Running,
            false,
        ];
        yield 'Unknown execution' => ['unknown', $token('unknown'), true, true, Response::HTTP_NOT_FOUND];
        yield 'Storage that does not keep the stop requests' => [
            'running',
            $token('running'),
            true,
            false,
            Response::HTTP_NOT_FOUND,
            BatchStatus::Running,
            false,
        ];
    }

    public function testStopWithoutCsrfProtection(): void
    {
        self::stopFixtures();
        $twig = new Environment(new FilesystemLoader());
        $controller = new JobController(
            self::$storage,
            null,
            self::security(view: true, stop: true),
            $twig,
            new ConfigurableTemplating('unused', []),
            new PaginationConfiguration(20, 2),
            new UrlGenerator(new RouteCollection(), new RequestContext()),
            new JobExecutionStopper(self::$storage, new SystemClock()),
            null,
        );

        try {
            $controller->stop(
                Request::create('/jobs/export/running/stop', 'POST', ['_token' => 'anything']),
                'export',
                'running',
            );
            self::fail('The execution should not be stopped');
        } catch (BadRequestHttpException) {
        }

        self::assertFalse(self::$storage->isStopRequested('export', 'running'));
    }

    #[DataProvider('logs')]
    public function testLogs(
        \Closure $fixtures,
        string $job,
        string $id,
        JobSecurity $security,
        int $expectedStatus,
        string $expectedLogs = '',
    ): void {
        $fixtures();

        $response = $this->response(
            fn(JobController $controller) => $controller->logs($job, $id),
            null,
            $security,
            new ConfigurableTemplating('unused', []),
        );

        self::assertSame($expectedStatus, $response->getStatusCode());
        if ($expectedStatus === Response::HTTP_OK) {
            self::assertSame("attachment; filename={$job}-{$id}.log", $response->headers->get('Content-Disposition'));
            self::assertSame('application/log', $response->headers->get('Content-Type'));
            \ob_start();
            $response->sendContent();
            $content = \ob_get_clean();
            self::assertSame($expectedLogs, $content);
        }
    }

    public static function logs(): \Generator
    {
        foreach (self::securities() as [$security, $granted]) {
            $status = $granted ? Response::HTTP_OK : Response::HTTP_FORBIDDEN;
            yield [
                function () {
                    $execution = JobExecution::createRoot(
                        '64f1f6d5e7e18',
                        'export',
                        logger: new InMemoryJobExecutionLogger(
                            new SystemClock(),
                            <<<LOG
                            [2021-01-01T10:00:00.000000+01:00] INFO: Lorem ipsum []
                            [2021-01-01T10:30:00.000000+01:00] DEBUG: Dolor sit amet []
                            LOG,
                        ),
                    );
                    self::$storage->store($execution);
                },
                'export',
                '64f1f6d5e7e18',
                $security,
                $status,
                <<<LOG
                [2021-01-01T10:00:00.000000+01:00] INFO: Lorem ipsum []
                [2021-01-01T10:30:00.000000+01:00] DEBUG: Dolor sit amet []

                LOG,
            ];
            yield [
                fn() => null,
                'job.unknown',
                'unknown_id',
                $security,
                Response::HTTP_NOT_FOUND,
            ];
        }
    }

    /**
     * @return \Generator<FormFactoryInterface|null>
     */
    private static function formFactories(): \Generator
    {
        yield null;
        yield Forms::createFormFactoryBuilder()
            ->addExtensions([
                new CsrfExtension(new CsrfTokenManager()),
            ])
            ->addTypeExtensions([
                new FormTypeHttpFoundationExtension(),
            ])
            ->addTypes([
                new JobFilterType(['export', 'import']),
            ])
            ->getFormFactory();
    }

    /**
     * @return \Generator<array{0: JobSecurity, 1: bool}>
     */
    private static function securities(): \Generator
    {
        foreach ([true, false] as $granted) {
            yield [
                new JobSecurity(
                    new class($granted) implements AuthorizationCheckerInterface {
                        public function __construct(private readonly bool $granted)
                        {
                        }

                        public function isGranted(
                            mixed $attribute,
                            mixed $subject = null,
                            AccessDecision|null $accessDecision = null,
                        ): bool {
                            return $this->granted;
                        }
                    },
                    'ROLE_UNUSED',
                    'ROLE_UNUSED',
                    'ROLE_UNUSED',
                    'ROLE_UNUSED',
                    'ROLE_UNUSED',
                ),
                $granted,
            ];
        }
    }

    /**
     * Executions of the "export" job, whose id is their status, and one running whose stop was requested.
     */
    private static function stopFixtures(): void
    {
        $statuses = [
            'pending' => BatchStatus::Pending,
            'running' => BatchStatus::Running,
            'requested' => BatchStatus::Running,
            'completed' => BatchStatus::Completed,
            'failed' => BatchStatus::Failed,
            'stopped' => BatchStatus::Stopped,
        ];
        foreach ($statuses as $id => $status) {
            $execution = JobExecution::createRoot($id, 'export', new NullJobExecutionLogger(), $status);
            $execution->addChildExecution($execution->createChildExecution('download'));
            if ($id === 'requested' || $id === 'stopped') {
                $execution->setStopRequestedAt(new \DateTimeImmutable('2026-12-12 10:00:00'));
            }
            self::$storage->store($execution);
        }
    }

    private static function security(bool $view, bool $stop): JobSecurity
    {
        return new JobSecurity(
            new class($view, $stop) implements AuthorizationCheckerInterface {
                public function __construct(
                    private readonly bool $view,
                    private readonly bool $stop,
                ) {
                }

                public function isGranted(
                    mixed $attribute,
                    mixed $subject = null,
                    AccessDecision|null $accessDecision = null,
                ): bool {
                    return $attribute === 'ROLE_STOP' ? $this->stop : $this->view;
                }
            },
            'ROLE_VIEW',
            'ROLE_VIEW',
            'ROLE_VIEW',
            'ROLE_VIEW',
            'ROLE_STOP',
        );
    }

    /**
     * @return \Generator<TemplatingInterface>
     */
    private static function templatings(): \Generator
    {
        yield new ConfigurableTemplating('@YokaiBatch/bootstrap5', ['base_template' => 'base.html.twig']);
        // todo one day, test with sonata, but it is too much pain to setup actually
    }

    /**
     * @param \Closure(JobController): Response $closure
     */
    private function response(
        \Closure $closure,
        FormFactoryInterface|null $formFactory,
        JobSecurity $security,
        TemplatingInterface $templating,
        bool $stoppable = false,
    ): Response {
        try {
            return $closure($this->controller($formFactory, $security, $templating, stoppable: $stoppable));
        } catch (HttpException $exception) {
            return new Response(status: $exception->getStatusCode());
        } catch (AccessDeniedException) {
            return new Response(status: Response::HTTP_FORBIDDEN);
        }
    }

    /**
     * @param bool $stoppable Whether job executions can be stopped: with a stopper, and a CSRF token manager.
     */
    private function controller(
        FormFactoryInterface|null $formFactory,
        JobSecurity $security,
        TemplatingInterface $templating,
        QueryableJobExecutionStorageInterface|null $storage = null,
        bool $stoppable = false,
    ): JobController {
        $twig = new Environment(
            $loader = new FilesystemLoader(
                \array_filter([
                    __DIR__ . '/templates',
                    __DIR__ . '/../../../../../vendor/symfony/twig-bridge/Resources/views/Form',
                    __DIR__ . '/../../../vendor/symfony/twig-bridge/Resources/views/Form',
                ], 'is_dir'),
            ),
        );
        $loader->addPath(__DIR__ . '/../../../src/Resources/views', 'YokaiBatch');
        $translator = new Translator('en');
        $translator->addLoader('xlf', new XliffFileLoader());
        $translator->addResource(
            'xlf',
            __DIR__ . '/../../../src/Resources/translations/YokaiBatchBundle.en.xlf',
            'en',
            'YokaiBatchBundle',
        );
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addExtension(new FormExtension());
        $urlGenerator = new UrlGenerator(
            (new PhpFileLoader(new FileLocator()))->load(__DIR__ . '/../../../src/Resources/routing/ui.php'),
            new RequestContext(),
        );
        $twig->addExtension(new RoutingExtension($urlGenerator));
        $twig->addExtension(new TwigExtension($security));
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([
            FormRenderer::class => fn() => new FormRenderer(
                new TwigRendererEngine(['form_div_layout.html.twig'], $twig),
                new CsrfTokenManager(),
            ),
        ]));

        return new JobController(
            $storage ?? self::$storage,
            $formFactory,
            $security,
            $twig,
            $templating,
            new PaginationConfiguration(20, 2),
            $urlGenerator,
            $stoppable ? new JobExecutionStopper(self::$storage, new SystemClock()) : null,
            $stoppable ? self::csrfTokenManager() : null,
        );
    }

    /**
     * A token manager whose token is the id of the token, prefixed with "token-".
     */
    private static function csrfTokenManager(): CsrfTokenManagerInterface
    {
        return new class implements CsrfTokenManagerInterface {
            public function getToken(string $tokenId): CsrfToken
            {
                return new CsrfToken($tokenId, 'token-' . $tokenId);
            }

            public function refreshToken(string $tokenId): CsrfToken
            {
                return $this->getToken($tokenId);
            }

            public function removeToken(string $tokenId): string|null
            {
                return null;
            }

            public function isTokenValid(CsrfToken $token): bool
            {
                return $token->getValue() === 'token-' . $token->getId();
            }
        };
    }

    private static function fixtures(int $count, array $attributes = []): void
    {
        for ($i = 0; $i < $count; $i++) {
            $values = \array_merge(
                [
                    'id' => \uniqid(),
                    'jobName' => \array_rand(\array_flip(['export', 'import'])),
                    'status' => BatchStatus::from(\array_rand(\array_flip([
                        BatchStatus::Pending->value,
                        BatchStatus::Running->value,
                        BatchStatus::Completed->value,
                        BatchStatus::Failed->value,
                    ]))),
                    'startTime' => $start = (new \DateTimeImmutable())->setTimestamp(\random_int(0, \time() - 10)),
                    'endTime' => (new \DateTimeImmutable())->setTimestamp(
                        \random_int($start->getTimestamp(), \time() - 10),
                    ),
                ],
                $attributes,
            );

            $execution = JobExecution::createRoot(
                $values['id'],
                $values['jobName'],
                new NullJobExecutionLogger(),
                $values['status'],
            );
            if ($execution->getStatus() !== BatchStatus::Pending) {
                $execution->setStartTime($values['startTime']);
                if ($execution->getStatus() !== BatchStatus::Running) {
                    $execution->setEndTime($values['endTime']);
                }
            }

            self::$storage->store($execution);
        }
    }

    private static function assertSelectorTextContains(Crawler $crawler, string $selector, string $text): void
    {
        self::assertThat($crawler, LogicalAnd::fromConstraints(
            new DomCrawlerConstraint\CrawlerSelectorExists($selector),
            new DomCrawlerConstraint\CrawlerSelectorTextContains($selector, $text),
        ));
    }

    private static function assertBootstrap4MarkupAbsent(Crawler $page): void
    {
        self::assertCount(0, $page->filter('[data-toggle]'));
        self::assertCount(0, $page->filter('[class*="badge-"]'));
        self::assertCount(0, $page->filter('.btn-default'));
        self::assertCount(0, $page->filter('i, .fa'));
    }

    private static function assertResponseStatusCodeSame(Response $response, int $expectedCode): void
    {
        self::assertThat($response, new ResponseConstraint\ResponseStatusCodeSame($expectedCode));
    }
}
