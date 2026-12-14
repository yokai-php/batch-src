<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Controller;

use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use Twig\Environment;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Form\JobFilter;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Form\JobFilterType;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\JobSecurity;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\PaginationConfiguration;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\TemplatingInterface;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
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
                ]),
            ),
        );
    }

    /**
     * Download {@see JobExecution} logs, not found when there are none.
     */
    public function logs(string $job, string $id): Response
    {
        try {
            $execution = $this->jobExecutionStorage->retrieve($job, $id);
        } catch (JobExecutionNotFoundException $exception) {
            throw new NotFoundHttpException(previous: $exception);
        }

        $this->security->denyAccessUnlessGrantedLogs($execution);

        // Start reading the logs to know if there are any: logs written to a file of another server,
        // or a log file removed since, are not found rather than downloaded as an empty file.
        $logger = $execution->getLogger();
        $lines = (static fn(): \Generator => yield from $logger->getLogs())();
        if (!$lines->valid()) {
            throw new NotFoundHttpException('This job execution has no logs.');
        }

        $filename = \sprintf('%s-%s.log', $execution->getJobName(), $execution->getId());
        $response = new StreamedResponse(static function () use ($lines): void {
            foreach ($lines as $line) {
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
