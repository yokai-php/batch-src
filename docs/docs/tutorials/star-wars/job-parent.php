<?php

namespace App\Job\Import;

use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Job\AbstractDecoratedJob;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobWithChildJobs;

#[AsJob(self::NAME)]
final class ImportStarWarsJob extends AbstractDecoratedJob
{
    public const NAME = 'starwars_import';

    public function __construct(JobExecutionTicker $ticker, JobExecutor $jobExecutor)
    {
        parent::__construct(
            new JobWithChildJobs($ticker, $jobExecutor, [
                ImportStarWarsPlanetJob::NAME,
                ImportStarWarsSpecieJob::NAME,
                ImportStarWarsCharacterJob::NAME,
            ]),
        );
    }
}
