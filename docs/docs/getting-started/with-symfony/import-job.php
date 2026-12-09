<?php

declare(strict_types=1);

namespace App\Job;

use Yokai\Batch\Bridge\Symfony\Framework\JobWithStaticNameInterface;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\JobExecution;

final class ImportJob implements JobInterface, JobWithStaticNameInterface
{
    public static function getJobName(): string
    {
        return 'import';
    }

    public function execute(JobExecution $jobExecution): void
    {
        // an exception is thrown if the "path" parameter was not given at launch
        $fileToImport = $jobExecution->getParameter('path');
        // your import logic here
    }
}
