<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Yokai\Batch\Storage\JobExecutionOverviewInterface;

/**
 * @extends Voter<string, JobExecutionOverviewInterface|null>
 */
final class JobVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, ['JOB_LIST', 'JOB_VIEW', 'JOB_TRACES', 'JOB_LOGS'], true);
    }

    /**
     * @param JobExecutionOverviewInterface|null $subject null for JOB_LIST, the execution for all other attributes:
     *                                                    a JobExecutionOverview in the list, a JobExecution elsewhere
     */
    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        Vote|null $vote = null,
    ): bool {
        if ($token->getUser() === null) {
            return false;
        }

        // every authenticated user can see the list of executions
        if (!$subject instanceof JobExecutionOverviewInterface) {
            return $attribute === 'JOB_LIST';
        }

        // administrators can do anything, other users can only see the public jobs
        return \in_array('ROLE_ADMIN', $token->getRoleNames(), true)
            || ($attribute !== 'JOB_TRACES' && \str_starts_with($subject->getJobName(), 'public.'));
    }
}
