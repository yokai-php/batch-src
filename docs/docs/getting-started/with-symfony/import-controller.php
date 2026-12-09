<?php

declare(strict_types=1);

namespace App\Controller;

use App\Job\ImportJob;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Yokai\Batch\Launcher\JobLauncherInterface;

final class ImportController extends AbstractController
{
    #[Route('/import', name: 'import')]
    public function __invoke(JobLauncherInterface $jobLauncher): Response
    {
        $jobExecution = $jobLauncher->launch(ImportJob::getJobName(), ['path' => '/path/to/file/to/import']);

        // with the default launcher, the job is already done at this point
        // with an asynchronous launcher, it might not even have started
        return new Response(\sprintf('Import launched, job execution id is "%s".', $jobExecution->getId()));
    }
}
