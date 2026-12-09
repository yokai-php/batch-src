<?php

declare(strict_types=1);

namespace App\Controller;

use App\Job\ImportJob;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Yokai\Batch\Launcher\JobLauncherInterface;

final class ImportController extends AbstractController
{
    public function __invoke(JobLauncherInterface $jobLauncher): Response
    {
        $jobExecution = $jobLauncher->launch(ImportJob::getJobName());
        // now you can look for information in JobExecution
        // or if execution is asynchronous, redirect user to a UI where they will watch it 🍿

        return new Response('Import launched.');
    }
}
