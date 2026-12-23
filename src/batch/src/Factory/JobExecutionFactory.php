<?php

declare(strict_types=1);

namespace Yokai\Batch\Factory;

use Psr\Clock\ClockInterface;
use Yokai\Batch\Clock\DefaultTimezone;
use Yokai\Batch\JobExecution;
use Yokai\Batch\JobParameters;
use Yokai\Batch\Reporting\ReportingPolicyInterface;
use Yokai\Batch\Reporting\TieredReportingPolicy;

/**
 * Create a {@see JobExecution} from scalar members.
 */
final readonly class JobExecutionFactory
{
    private ReportingPolicyInterface $reportingPolicy;

    /**
     * @param ReportingPolicyInterface|null $reportingPolicy The reporting policy of the jobs that have none of their own,
     *                                                   defaults to {@see TieredReportingPolicy::default()}.
     * @param array<string, ReportingPolicyInterface> $reportingPolicies The reporting policy of some jobs, by job name.
     */
    public function __construct(
        private JobExecutionIdGeneratorInterface $idGenerator,
        private JobExecutionParametersBuilderInterface $parametersBuilder,
        private JobExecutionLoggerFactoryInterface $loggerFactory,
        private ClockInterface $clock,
        ReportingPolicyInterface|null $reportingPolicy = null,
        private array $reportingPolicies = [],
    ) {
        $this->reportingPolicy = $reportingPolicy ?? TieredReportingPolicy::default();
    }

    /**
     * Create a {@see JobExecution}.
     *
     * @param array<string, mixed> $configuration
     */
    public function create(string $name, array $configuration = []): JobExecution
    {
        $configuration += $this->parametersBuilder->build($name);
        /** @var string $id */
        $id = $configuration['_id'] ??= $this->idGenerator->generate();

        $jobExecution = JobExecution::createRoot(
            id: $id,
            jobName: $name,
            logger: $this->loggerFactory->create($id),
            parameters: new JobParameters($configuration),
            reportingPolicy: $this->getReportingPolicy($name),
        );
        $jobExecution->setLaunchedAt(DefaultTimezone::now($this->clock));

        return $jobExecution;
    }

    /**
     * The reporting policy of a job: its own, or the default one.
     * Child executions use the reporting policy of their root execution.
     */
    public function getReportingPolicy(string $jobName): ReportingPolicyInterface
    {
        return $this->reportingPolicies[$jobName] ?? $this->reportingPolicy;
    }
}
