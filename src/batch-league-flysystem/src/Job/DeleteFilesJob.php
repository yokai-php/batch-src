<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\League\Flysystem\Job;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemWriter;
use League\Flysystem\UnableToDeleteFile;
use Yokai\Batch\Bridge\League\Flysystem\FileFailure;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\Parameters\JobParameterAccessorInterface;
use Yokai\Batch\JobExecution;

/**
 * This job allows you to delete files from a filesystem.
 */
final class DeleteFilesJob implements JobInterface
{
    public function __construct(
        private readonly JobParameterAccessorInterface $location,
        private readonly FilesystemWriter $filesystem,
    ) {
    }

    final public function execute(JobExecution $jobExecution): void
    {
        $config = $this->location->get($jobExecution);
        if (\is_string($config)) {
            $locations = [$config];
        } elseif (\is_array($config)) {
            $locations = $config;
        } else {
            throw UnexpectedValueException::type('string|string[]', $config);
        }

        foreach ($locations as $location) {
            if (!\is_string($location)) {
                throw UnexpectedValueException::type('string', $location);
            }

            try {
                $this->filesystem->delete($location);
            } catch (UnableToDeleteFile $exception) {
                FileFailure::add(
                    $jobExecution,
                    $exception,
                    'Unable to delete file "{file}" from filesystem.',
                    ['{file}' => $location],
                );

                continue;
            } catch (FilesystemException $exception) {
                FileFailure::add(
                    $jobExecution,
                    $exception,
                    'Unable to delete file "{file}".',
                    ['{file}' => $location],
                );

                continue;
            }

            $jobExecution->getLogger()->notice(
                'Deleted file from filesystem.',
                ['file' => $location],
            );
        }
    }
}
