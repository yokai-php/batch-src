<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Temporary directory where benchmarks write their files: job executions, logs, SQLite databases.
 */
final class Workspace
{
    public static function path(string $name): string
    {
        $path = \sys_get_temp_dir() . '/yokai-batch-benchmarks/' . $name;
        if (!\is_dir($path)) {
            \mkdir($path, 0777, true);
        }

        return $path;
    }

    public static function remove(string $name): void
    {
        $path = \sys_get_temp_dir() . '/yokai-batch-benchmarks/' . $name;
        if (!\is_dir($path)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            \assert($file instanceof SplFileInfo);
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($path);
    }
}
