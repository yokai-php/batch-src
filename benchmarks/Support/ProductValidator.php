<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks\Support;

use UnexpectedValueException;
use Yokai\Batch\Job\Item\Exception\SkipItemException;
use Yokai\Batch\Job\Item\ItemProcessorInterface;
use Yokai\Batch\Job\JobExecutionAwareInterface;
use Yokai\Batch\Job\JobExecutionAwareTrait;

/**
 * Skips the rows with an invalid email, as many import jobs do, and counts valid rows in the summary.
 * Being job execution aware, it keeps a reference to the last job execution, like any such component.
 */
final class ProductValidator implements ItemProcessorInterface, JobExecutionAwareInterface
{
    use JobExecutionAwareTrait;

    public const ON_ERROR = 'onError';
    public const WITH_WARNING = 'withWarning';
    public const JUST_SKIP = 'justSkip';

    public function __construct(
        private readonly string $skip,
    ) {
    }

    public function process(mixed $item): mixed
    {
        \assert(\is_array($item) && \is_string($item['email']));

        if (!\str_contains($item['email'], '@')) {
            throw match ($this->skip) {
                self::ON_ERROR => SkipItemException::onError($item, new UnexpectedValueException('Invalid email.')),
                self::WITH_WARNING => SkipItemException::withWarning($item, 'Invalid email.'),
                default => SkipItemException::justSkip($item),
            };
        }

        $this->getJobExecution()->getSummary()->increment('valid');

        return $item;
    }
}
