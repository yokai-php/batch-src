<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\League\Flysystem\Dummy;

use League\Flysystem\FilesystemException;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;

final class CannotListMemoryAdapter extends InMemoryFilesystemAdapter
{
    public function __construct(
        private readonly FilesystemException $exception,
    ) {
        parent::__construct();
    }

    public function listContents(string $path, bool $deep): iterable
    {
        throw $this->exception;
    }
}
