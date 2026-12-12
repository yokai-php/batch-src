<?php

declare(strict_types=1);

namespace App\Job;

use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;

#[AsJob(self::NAME)]
final class ImportJob implements JobInterface
{
    public const NAME = 'import';

    public function execute(JobExecution $jobExecution): void
    {
        // an exception is thrown if the "path" parameter was not given at launch
        $fileToImport = $jobExecution->getParameter('path');
        // your import logic here
    }
}
