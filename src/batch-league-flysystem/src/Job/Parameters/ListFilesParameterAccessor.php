<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\League\Flysystem\Job\Parameters;

use Closure;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemReader;
use Yokai\Batch\Exception\CannotAccessParameterException;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Parameters\JobParameterAccessorInterface;
use Yokai\Batch\JobExecution;

/**
 * This job parameter accessor implementation lists the files of a directory on a filesystem.
 * The value is the list of the paths of these files, sorted alphabetically.
 */
final readonly class ListFilesParameterAccessor implements JobParameterAccessorInterface
{
    public function __construct(
        private FilesystemReader $filesystem,
        /**
         * The directory to list files from.
         */
        private JobParameterAccessorInterface $location,
        /**
         * Whether files in subdirectories should be listed too.
         */
        private bool $deep = false,
        /**
         * Filter listed files: only files for which the closure returns true are kept.
         *
         * @var (Closure(FileAttributes): bool)|null
         */
        private Closure|null $filter = null,
    ) {
    }

    /**
     * Filter that accepts files with one of the extensions (case-insensitive).
     *
     * @return Closure(FileAttributes): bool
     */
    public static function withExtension(string ...$extensions): Closure
    {
        $extensions = \array_map(\strtolower(...), $extensions);

        return fn(FileAttributes $file): bool => \in_array(
            \strtolower(\pathinfo($file->path(), \PATHINFO_EXTENSION)),
            $extensions,
            true,
        );
    }

    /**
     * @return list<string>
     */
    public function get(JobExecution $execution): array
    {
        $location = $this->location->get($execution);
        if (!\is_string($location)) {
            throw UnexpectedValueException::type('string', $location);
        }

        $paths = [];

        try {
            foreach ($this->filesystem->listContents($location, $this->deep) as $attributes) {
                if (!$attributes instanceof FileAttributes) {
                    continue;
                }
                if ($this->filter !== null && !($this->filter)($attributes)) {
                    continue;
                }

                $paths[] = $attributes->path();
            }
        } catch (FilesystemException $exception) {
            throw new CannotAccessParameterException(
                \sprintf('Unable to list files in "%s".', $location),
                $exception,
            );
        }

        \sort($paths);

        return $paths;
    }
}
