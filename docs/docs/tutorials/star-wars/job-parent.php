<?php

declare(strict_types=1);

namespace App\Job\Import;

use Yokai\Batch\Bridge\Symfony\Framework\Attribute\AsJob;
use Yokai\Batch\Job\AbstractDecoratedJob;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobWithChildJobs;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

#[AsJob(self::NAME)]
final class ImportStarWarsJob extends AbstractDecoratedJob
{
    public const NAME = 'starwars_import';

    public function __construct(JobExecutionStorageInterface $executionStorage, JobExecutor $jobExecutor)
    {
        parent::__construct(
            new JobWithChildJobs($executionStorage, $jobExecutor, [
                ImportStarWarsPlanetJob::NAME,
                ImportStarWarsSpecieJob::NAME,
                ImportStarWarsCharacterJob::NAME,
            ]),
        );
    }
}
