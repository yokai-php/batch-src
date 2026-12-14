<?php

declare(strict_types=1);

use Yokai\Batch\Bridge\OpenSpout\Writer\FlatFileWriter;
use Yokai\Batch\Job\Item\Writer\Filesystem\JsonLinesWriter;
use Yokai\Batch\Job\Item\Writer\Filesystem\PartialOutput;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;

// When the job does not complete, the file is deleted.
new JsonLinesWriter(
    filePath: new StaticValueParameterAccessor('/path/to/file.jsonl'),
    onFailure: PartialOutput::Delete,
);

// The file is written to /path/to/file.xlsx.partial,
// and renamed to /path/to/file.xlsx only when the job completes.
new FlatFileWriter(
    filePath: new StaticValueParameterAccessor('/path/to/file.xlsx'),
    temporarySuffix: '.partial',
);
