<?php

declare(strict_types=1);

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemReader;
use Yokai\Batch\Bridge\League\Flysystem\Job\Parameters\ListFilesParameterAccessor;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;

/** @var FilesystemReader $filesystem */

// all files in the "inbox" directory
new ListFilesParameterAccessor(
    filesystem: $filesystem,
    location: new StaticValueParameterAccessor('inbox'),
);

// all CSV files in the "inbox" directory and its subdirectories
new ListFilesParameterAccessor(
    filesystem: $filesystem,
    location: new StaticValueParameterAccessor('inbox'),
    deep: true,
    filter: ListFilesParameterAccessor::withExtension('csv'),
);

// all files in the "inbox" directory, modified more than an hour ago
new ListFilesParameterAccessor(
    filesystem: $filesystem,
    location: new StaticValueParameterAccessor('inbox'),
    filter: fn(FileAttributes $file) => $file->lastModified() < \time() - 3600,
);
