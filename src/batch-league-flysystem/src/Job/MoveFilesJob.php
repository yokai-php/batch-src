<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\League\Flysystem\Job;

use Closure;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\FilesystemWriter;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use Yokai\Batch\Bridge\League\Flysystem\FileFailure;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Job\Parameters\JobParameterAccessorInterface;
use Yokai\Batch\JobExecution;

/**
 * This job allows you to move files from one filesystem ot another.
 */
final class MoveFilesJob implements JobInterface
{
    public function __construct(
        private readonly JobParameterAccessorInterface $location,
        private readonly FilesystemOperator $source,
        private readonly FilesystemWriter $destination,
        /**
         * Transform the location of each file on the destination filesystem.
         *
         * @var (Closure(string, JobExecution): string)|null
         */
        private readonly Closure|null $transformLocation = null,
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

        $transformLocation = $this->transformLocation ?? fn($sourceLocation) => $sourceLocation;
        foreach ($locations as $sourceLocation) {
            if (!\is_string($sourceLocation)) {
                throw UnexpectedValueException::type('string', $sourceLocation);
            }
            $destinationLocation = $transformLocation($sourceLocation, $jobExecution);
            if (!\is_string($destinationLocation)) {
                throw UnexpectedValueException::type('string', $destinationLocation);
            }

            try {
                $this->destination->writeStream(
                    $destinationLocation,
                    $this->source->readStream($sourceLocation),
                );
                $this->source->delete($sourceLocation);
            } catch (UnableToReadFile $exception) {
                FileFailure::add(
                    $jobExecution,
                    $exception,
                    'Unable to read file "{file}" from filesystem.',
                    ['{file}' => $sourceLocation],
                );

                continue;
            } catch (UnableToWriteFile $exception) {
                FileFailure::add(
                    $jobExecution,
                    $exception,
                    'Unable to write file "{file}" to filesystem.',
                    ['{file}' => $destinationLocation],
                );

                continue;
            } catch (UnableToDeleteFile $exception) {
                FileFailure::add(
                    $jobExecution,
                    $exception,
                    'Unable to delete file "{file}" from filesystem.',
                    ['{file}' => $sourceLocation],
                );

                continue;
            } catch (FilesystemException $exception) {
                FileFailure::add(
                    $jobExecution,
                    $exception,
                    'Unable to move file "{source}" to "{destination}".',
                    ['{source}' => $sourceLocation, '{destination}' => $destinationLocation],
                );

                continue;
            }

            $jobExecution->getLogger()->notice(
                'Moved file from filesystem to another.',
                ['source' => $sourceLocation, 'destination' => $destinationLocation],
            );
        }
    }
}
