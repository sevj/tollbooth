<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Inbound;

use Switchyard\Contracts\Partner\PartnerSectionProviderInterface;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Ui\Form\FormGuard;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\Controller\InboundController;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Requests\StartedObjects;
use Tollbooth\Dashboard\Shell;
use Tollbooth\Inbound\Expectation\Expectations;
use Tollbooth\Inbound\Polling;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\Receptions;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\SourceRegistry;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * @internal
 */
final class InboundDashboard
{
    public static function load(ContainerConfigurator $container, bool $monitoring): void
    {
        $services = $container->services();

        if (!$monitoring) {
            $services->set(StartedObjects::class)
                ->args([tagged_iterator('switchyard.caused_objects_provider'), tagged_iterator('switchyard.reference_resolver'), service('logger')->nullOnInvalid()]);
        }

        $services->set(InboundBoard::class)
            ->args([service(SourceRegistry::class), service(ReceptionStoreInterface::class), service(Expectations::class), service('clock')->nullOnInvalid()]);

        $services->set(InboundController::class)
            ->args([
                service(InboundBoard::class),
                service(ReceptionStoreInterface::class),
                service(Receptions::class),
                service(ReceptionHandling::class),
                service(Polling::class),
                service(StartedObjects::class),
                service(DashboardAccess::class),
                service(FormGuard::class),
                service(GroupCatalog::class),
                service(Shell::class),
                service('twig'),
                service('router'),
                service('security.token_storage')->nullOnInvalid(),
            ])
            ->public()
            ->tag('controller.service_arguments');

        if (interface_exists(PartnerSectionProviderInterface::class)) {
            $services->set(InboundPartnerSection::class)
                ->args([service(SourceRegistry::class), service(InboundBoard::class), service(GroupCatalog::class), service('router'), service('translator')->nullOnInvalid()])
                ->tag('switchyard.partner_section_provider');
        }

        if (interface_exists(ObjectReferenceResolverInterface::class)) {
            $services->set(InboundReferenceResolver::class)
                ->args([service(ReceptionStoreInterface::class), service(GroupCatalog::class), service('router'), service(DashboardAccess::class)])
                ->tag('switchyard.reference_resolver');
        }
    }
}
