<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\UserInterface;

use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionOverview;

/**
 * User interface security facade.
 * The security may not be installed, or configured, but this class will still be called.
 */
final readonly class JobSecurity
{
    public function __construct(
        private AuthorizationCheckerInterface|null $authorizationChecker,
        private string $listAttribute,
        private string $viewAttribute,
        private string $tracesAttribute,
        private string $logsAttribute,
        private string $stopAttribute,
    ) {
    }

    /**
     * Deny access unless granted to access {@see JobExecution} list.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedList(): void
    {
        $this->denyAccessUnlessGranted($this->listAttribute);
    }

    /**
     * Deny access unless granted to access {@see JobExecution} detail.
     * The voters are given a {@see JobExecutionOverview}, even for a complete {@see JobExecution}.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedView(JobExecution|JobExecutionOverview $execution): void
    {
        $this->denyAccessUnlessGranted($this->viewAttribute, $this->overview($execution));
    }

    /**
     * Deny access unless granted to access {@see JobExecution} traces.
     * The voters are given a {@see JobExecutionOverview}, even for a complete {@see JobExecution}.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedTraces(JobExecution|JobExecutionOverview $execution): void
    {
        $this->denyAccessUnlessGranted($this->tracesAttribute, $this->overview($execution));
    }

    /**
     * Deny access unless granted to access {@see JobExecution} logs.
     * The voters are given a {@see JobExecutionOverview}, even for a complete {@see JobExecution}.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedLogs(JobExecution|JobExecutionOverview $execution): void
    {
        $this->denyAccessUnlessGranted($this->logsAttribute, $this->overview($execution));
    }

    /**
     * Voters decide on the overview only, so the same execution gets the same decision in the list and on its page.
     */
    private function overview(JobExecution|JobExecutionOverview $execution): JobExecutionOverview
    {
        if ($execution instanceof JobExecution) {
            return JobExecutionOverview::fromJobExecution($execution);
        }

        return $execution;
    }

    /**
     * Deny access unless granted to stop a {@see JobExecution}.
     * The voters are given a {@see JobExecutionOverview}, even for a complete {@see JobExecution}.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedStop(JobExecution|JobExecutionOverview $execution): void
    {
        $this->denyAccessUnlessGranted($this->stopAttribute, $this->overview($execution));
    }

    /**
     * @throws AccessDeniedException
     */
    private function denyAccessUnlessGranted(mixed $attribute, mixed $subject = null): void
    {
        if ($this->authorizationChecker === null) {
            return;
        }
        if (!$this->authorizationChecker->isGranted($attribute, $subject)) {
            $exception = new AccessDeniedException();
            $exception->setAttributes([$attribute]);
            $exception->setSubject($subject);

            throw $exception;
        }
    }
}
