<?php

declare(strict_types=1);

use League\Flysystem\FilesystemWriter;
use Yokai\Batch\Bridge\League\Flysystem\Job\DeleteFilesJob;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;

/** @var FilesystemWriter $filesystem */

new DeleteFilesJob(
    location: new StaticValueParameterAccessor('users.jsonl'),
    filesystem: $filesystem,
);
