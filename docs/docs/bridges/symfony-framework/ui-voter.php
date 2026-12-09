<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Yokai\Batch\JobExecution;

/**
 * @extends Voter<string, JobExecution|null>
 */
final class JobVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, ['ROLE_JOB_LIST', 'ROLE_JOB_VIEW', 'ROLE_JOB_TRACES', 'ROLE_JOB_LOGS'], true);
    }

    /**
     * @param JobExecution|null $subject null for ROLE_JOB_LIST, the JobExecution for all other attributes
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
        if (!$subject instanceof JobExecution) {
            return $attribute === 'ROLE_JOB_LIST';
        }

        // administrators can do anything, other users can only see the public jobs
        return \in_array('ROLE_ADMIN', $token->getRoleNames(), true)
            || ($attribute !== 'ROLE_JOB_TRACES' && \str_starts_with($subject->getJobName(), 'public.'));
    }
}
