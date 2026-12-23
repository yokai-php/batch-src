<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Controller\JobController;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\JobSecurity;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\PaginationConfiguration;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating\TemplatingInterface;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\TwigExtension;
use Yokai\Batch\Job\JobExecutionStopper;
use Yokai\Batch\Storage\JobExecutionStorageInterface;

return static function (ContainerConfigurator $container): void {
    $container->services()

        ->set(JobController::class)
            ->args([
                service(JobExecutionStorageInterface::class),
                service(FormFactoryInterface::class)->nullOnInvalid(),
                service(JobSecurity::class),
                service(Environment::class),
                service(TemplatingInterface::class),
                service(PaginationConfiguration::class),
                service(UrlGeneratorInterface::class),
                service(JobExecutionStopper::class)->nullOnInvalid(),
                service(CsrfTokenManagerInterface::class)->nullOnInvalid(),
            ])
            ->tag('controller.service_arguments')

        ->set(JobSecurity::class)
            ->args([
                service(AuthorizationCheckerInterface::class)->nullOnInvalid(),
                param('yokai_batch.ui.security_list_attribute'),
                param('yokai_batch.ui.security_view_attribute'),
                param('yokai_batch.ui.security_traces_attribute'),
                param('yokai_batch.ui.security_logs_attribute'),
                param('yokai_batch.ui.security_stop_attribute'),
            ])

        ->set(TwigExtension::class)
            ->args([
                service(JobSecurity::class),
            ])
            ->tag('twig.extension')
    ;
};
