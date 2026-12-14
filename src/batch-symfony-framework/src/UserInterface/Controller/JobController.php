<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Controller;

use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Throwable;
use Twig\Environment;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Form\JobFilter;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Form\JobFilterType;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\JobSecurity;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\PaginationConfiguration;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\TemplatingInterface;
use Yokai\Batch\Exception\CannotStopJobExecutionException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionOverview;
use Yokai\Batch\Storage\QueryableJobExecutionStorageInterface;
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\Storage\SortDirection;

/**
 * Controller handling HTTP layer of user interface.
 */
final readonly class JobController
{
    public function __construct(
        private QueryableJobExecutionStorageInterface $jobExecutionStorage,
        private FormFactoryInterface|null $formFactory,
        private JobSecurity $security,
        private Environment $twig,
        private TemplatingInterface $templating,
        private PaginationConfiguration $paginationConfiguration,
        private UrlGeneratorInterface $urlGenerator,
        /**
         * Null when the storage does not keep the stop requests: job executions cannot be stopped.
         */
        private JobExecutionStopper|null $stopper,
        /**
         * Null when CSRF protection is not enabled: job executions cannot be stopped from the user interface.
         */
        private CsrfTokenManagerInterface|null $csrfTokenManager,
    ) {
    }

    /**
     * List/filter {@see JobExecution} and view it in a Twig template.
     * The list shows {@see JobExecutionOverview}, not to load what the list does not show (warnings, logs, etc.).
     */
    public function list(Request $request): Response
    {
        $this->security->denyAccessUnlessGrantedList();

        $page = $request->query->getInt('page', 1);
        $sort = (string)$request->query->get('sort', SortDirection::StartDesc->value);

        $query = new QueryBuilder();

        $filter = null;
        $filters = null;
        if ($this->formFactory !== null) {
            $filter = $this->formFactory->createNamed(
                'filter',
                JobFilterType::class,
                $data = new JobFilter(),
                [
                    'method' => Request::METHOD_GET,
                    'csrf_protection' => false,
                ],
            );
            $filter->handleRequest($request);

            $query->jobs($data->jobs);
            $query->statuses($data->statuses);

            // find out which filters were used
            $filters = [];
            foreach (\get_object_vars($data) as $field => $value) {
                if ($value !== []) {
                    $filters[] = $field;
                }
            }
        }

        // count total matching executions before applying limit (for pagination)
        $total = $this->jobExecutionStorage->count($query->getQuery());
        $pageSize = $this->paginationConfiguration->pageSize;
        $totalPages = (int)\ceil($total / $pageSize);

        try {
            $query->limit($pageSize, $pageSize * ($page - 1));
            $sort = SortDirection::from($sort);
            $query->sort($sort);
        } catch (Throwable $exception) {
            throw new BadRequestHttpException(previous: $exception);
        }

        // transform iterable executions to array
        $executions = [];
        foreach ($this->jobExecutionStorage->overview($query->getQuery()) as $execution) {
            $executions[] = $execution;
        }

        // prepare sort variable for view
        $sort = [
            'parameter' => 'sort',
            'current' => $sort->value,
            'desc' => \in_array($sort, [SortDirection::StartDesc, SortDirection::EndDesc], true),
            // sort by execution start info
            'start' => [
                'switch' => ($sort === SortDirection::StartDesc ? SortDirection::StartAsc : SortDirection::StartDesc)->value,
                'sorted' => \in_array($sort, [SortDirection::StartAsc, SortDirection::StartDesc], true),
            ],
            // sort by execution end info
            'end' => [
                'switch' => ($sort === SortDirection::EndDesc ? SortDirection::EndAsc : SortDirection::EndDesc)->value,
                'sorted' => \in_array($sort, [SortDirection::EndAsc, SortDirection::EndDesc], true),
            ],
        ];
        // prepare pagination variable for view
        $pagination = [
            'parameter' => 'page',
            'per_page' => $pageSize,
            'page_range' => $this->paginationConfiguration->pageRange,
            'total' => $total,
            'total_pages' => $totalPages,
            'results' => \count($executions),
            'current' => $page,
            'is' => [
                'first' => $page === 1,
                'last' => $page >= $totalPages || $totalPages === 0,
            ],
            'prev' => ['enabled' => $page > 1, 'value' => $page - 1],
            'next' => ['enabled' => $page < $totalPages, 'value' => $page + 1],
            'last' => ['enabled' => $page < $totalPages, 'value' => $totalPages],
        ];

        return new Response(
            $this->twig->render(
                $this->templating->name('list.html.twig'),
                $this->templating->context([
                    'executions' => $executions,
                    'form' => $filter?->createView(),
                    'sort' => $sort,
                    'filters' => $filters,
                    'pagination' => $pagination,
                ]),
            ),
        );
    }

    /**
     * View {@see JobExecution} details in a Twig template.
     */
    public function view(string $job, string $id, string|null $path = null): Response
    {
        try {
            $execution = $this->jobExecutionStorage->retrieve($job, $id);
        } catch (JobExecutionNotFoundException $exception) {
            throw new NotFoundHttpException(previous: $exception);
        }

        $this->security->denyAccessUnlessGrantedView($execution);

        $executionsPath = [
            '' => $execution,
        ];
        if ($path !== null) {
            $parentPath = [];
            foreach (\explode('|', $path) as $childName) {
                $execution = $execution->getChildExecution($childName) ?? throw new NotFoundHttpException();
                $parentPath[] = $childName;
                $executionsPath[\implode('|', $parentPath)] = $execution;
            }
        }

        $pathPrefix = '';
        if ($path !== null) {
            $pathPrefix = $path . '|';
        }

        return new Response(
            $this->twig->render(
                $this->templating->name('show.html.twig'),
                $this->templating->context([
                    'execution' => $execution,
                    'pathPrefix' => $pathPrefix,
                    'executionsPath' => $executionsPath,
                    // The stop button is on the page of the root execution only
                    'stopToken' => $path === null ? $this->stopToken($execution) : null,
                ]),
            ),
        );
    }

    /**
     * Stop a {@see JobExecution}, or request it to stop if it is running, then redirect to its page.
     */
    public function stop(Request $request, string $job, string $id): Response
    {
        if ($this->stopper === null) {
            throw new NotFoundHttpException('The job execution storage does not support stopping a job execution.');
        }

        try {
            $execution = $this->jobExecutionStorage->retrieve($job, $id);
        } catch (JobExecutionNotFoundException $exception) {
            throw new NotFoundHttpException(previous: $exception);
        }

        $this->security->denyAccessUnlessGrantedStop($execution);

        $token = new CsrfToken(self::stopTokenId($execution), $request->request->getString('_token'));
        if ($this->csrfTokenManager === null || !$this->csrfTokenManager->isTokenValid($token)) {
            throw new BadRequestHttpException('Invalid CSRF token.');
        }

        try {
            $this->stopper->stop($execution);
        } catch (CannotStopJobExecutionException) {
            // It has ended meanwhile: its page shows how
        }

        return new RedirectResponse(
            $this->urlGenerator->generate('yokai_batch.job_view', ['job' => $job, 'id' => $id]),
            Response::HTTP_SEE_OTHER,
        );
    }

    /**
     * The CSRF token of the stop button of a {@see JobExecution},
     * or null if the user interface does not offer to stop it.
     */
    private function stopToken(JobExecution $execution): string|null
    {
        if ($this->stopper === null || $this->csrfTokenManager === null) {
            return null;
        }
        if (!\in_array($execution->getStatus(), [BatchStatus::Pending, BatchStatus::Running], true)) {
            return null;
        }

        try {
            $this->security->denyAccessUnlessGrantedStop($execution);
        } catch (AccessDeniedException) {
            return null;
        }

        return $this->csrfTokenManager->getToken(self::stopTokenId($execution))->getValue();
    }

    private static function stopTokenId(JobExecution $execution): string
    {
        return \sprintf('yokai_batch.job_stop.%s.%s', $execution->getJobName(), $execution->getId());
    }

    /**
     * Download {@see JobExecution} logs.
     */
    public function logs(string $job, string $id): Response
    {
        try {
            $execution = $this->jobExecutionStorage->retrieve($job, $id);
        } catch (JobExecutionNotFoundException $exception) {
            throw new NotFoundHttpException(previous: $exception);
        }

        $this->security->denyAccessUnlessGrantedLogs($execution);

        $filename = \sprintf('%s-%s.log', $execution->getJobName(), $execution->getId());
        $response = new StreamedResponse(static function () use ($execution): void {
            foreach ($execution->getLogger()->getLogs() as $line) {
                echo $line . \PHP_EOL;
            }
        });
        $response->headers->set(
            'Content-Disposition',
            $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename),
        );
        $response->headers->set('Content-Type', 'application/log');

        return $response;
    }
}
