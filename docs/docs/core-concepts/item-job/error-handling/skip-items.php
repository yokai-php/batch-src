<?php

declare(strict_types=1);

use Yokai\Batch\Job\Item\Exception\SkipItemException;
use Yokai\Batch\Job\Item\ItemProcessorInterface;

final class SkipInvalidRowProcessor implements ItemProcessorInterface
{
    public function process(mixed $item): mixed
    {
        // Empty row: nothing to report, just do not write it.
        if ($item === []) {
            throw SkipItemException::justSkip($item);
        }

        // Suspicious row: skip it and leave a warning on the job execution.
        if (!isset($item['email'])) {
            throw SkipItemException::withWarning($item, 'The row has no email.', ['source' => 'users.csv']);
        }

        // Row that cannot be handled: skip it and leave the exception details on the job execution.
        try {
            $item['birthdate'] = new DateTimeImmutable($item['birthdate']);
        } catch (Exception $exception) {
            throw SkipItemException::onError($item, $exception);
        }

        return $item;
    }
}
