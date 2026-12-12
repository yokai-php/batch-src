<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\UserInterface;

use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\JobExecutionOverview;
use Yokai\Batch\Storage\JobExecutionOverviewInterface;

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
     * The subject is a {@see JobExecutionOverview} in the list, a {@see JobExecution} anywhere else.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedView(JobExecutionOverviewInterface $execution): void
    {
        $this->denyAccessUnlessGranted($this->viewAttribute, $execution);
    }

    /**
     * Deny access unless granted to access {@see JobExecution} traces.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedTraces(JobExecution $execution): void
    {
        $this->denyAccessUnlessGranted($this->tracesAttribute, $execution);
    }

    /**
     * Deny access unless granted to access {@see JobExecution} logs.
     * The subject is a {@see JobExecutionOverview} in the list, a {@see JobExecution} anywhere else.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedLogs(JobExecutionOverviewInterface $execution): void
    {
        $this->denyAccessUnlessGranted($this->logsAttribute, $execution);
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
