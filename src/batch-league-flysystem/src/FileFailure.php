<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\League\Flysystem;

use League\Flysystem\FilesystemException;
use Yokai\Batch\Failure;
use Yokai\Batch\JobExecution;

/**
 * Adds the failure of an operation on a file to a job execution, with the files involved in its parameters.
 * The message of the failure names these files, followed by the message of the exception,
 * so that the single line logged for the failure tells which file could not be read, written or deleted.
 *
 * @internal
 */
final class FileFailure
{
    /**
     * @param string                $message    What could not be done, naming the files with the placeholders
     *                                          of the parameters ("Unable to read file "{file}" from filesystem.").
     * @param array<string, string> $parameters The files involved, by placeholder (["{file}" => "path/to/file.txt"]).
     */
    public static function add(
        JobExecution $execution,
        FilesystemException $exception,
        string $message,
        array $parameters,
    ): void {
        $failure = Failure::fromException($exception, $parameters);
        $reason = \trim($failure->getMessage());

        $execution->addFailure(
            new Failure(
                $failure->getClass(),
                $reason === '' ? $message : $message . ' ' . $reason,
                $failure->getCode(),
                $failure->getParameters(),
                $failure->getTrace(),
            ),
        );
    }
}
