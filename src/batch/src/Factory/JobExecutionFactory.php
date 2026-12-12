<?php

declare(strict_types=1);

namespace Yokai\Batch\Factory;

use Psr\Clock\ClockInterface;
use Yokai\Batch\Clock\DefaultTimezone;
use Yokai\Batch\JobExecution;
use Yokai\Batch\JobParameters;
use Yokai\Batch\Reporting\TieredWarningPolicy;
use Yokai\Batch\Reporting\WarningPolicyInterface;

/**
 * Create a {@see JobExecution} from scalar members.
 */
final readonly class JobExecutionFactory
{
    private WarningPolicyInterface $warningPolicy;

    /**
     * @param WarningPolicyInterface|null $warningPolicy The warning policy of the jobs that have none of their own,
     *                                                   defaults to {@see TieredWarningPolicy::default()}.
     * @param array<string, WarningPolicyInterface> $warningPolicies The warning policy of some jobs, by job name.
     */
    public function __construct(
        private JobExecutionIdGeneratorInterface $idGenerator,
        private JobExecutionParametersBuilderInterface $parametersBuilder,
        private JobExecutionLoggerFactoryInterface $loggerFactory,
        private ClockInterface $clock,
        WarningPolicyInterface|null $warningPolicy = null,
        private array $warningPolicies = [],
    ) {
        $this->warningPolicy = $warningPolicy ?? TieredWarningPolicy::default();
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
            warningPolicy: $this->getWarningPolicy($name),
        );
        $jobExecution->setLaunchedAt(DefaultTimezone::now($this->clock));

        return $jobExecution;
    }

    /**
     * The warning policy of a job: its own, or the default one.
     * Child executions use the warning policy of their root execution.
     */
    public function getWarningPolicy(string $jobName): WarningPolicyInterface
    {
        return $this->warningPolicies[$jobName] ?? $this->warningPolicy;
    }
}
