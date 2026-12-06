<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Cron\CronExpression;
use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Switchyard\Contracts\Inbound\ReceptionFeedInterface;
use Switchyard\Contracts\Outcome\DeferredOutcome;
use Switchyard\Contracts\Schedule\RecurringTaskProviderInterface;
use Switchyard\Contracts\Schedule\SchedulableTargetProviderInterface;
use Switchyard\Contracts\Signal\AlertTypeProviderInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Messenger\MessageBusInterface;
use Tollbooth\Core\Health\HealthCheckInterface;
use Tollbooth\Core\Routing\RouteProviderInterface;
use Tollbooth\Inbound\Command\PollCommand;
use Tollbooth\Inbound\Command\PruneCommand;
use Tollbooth\Inbound\Command\ReplayCommand;
use Tollbooth\Inbound\Command\ResumeCommand;
use Tollbooth\Inbound\Command\SetupCommand;
use Tollbooth\Inbound\Doctrine\DoctrineReceptionStore;
use Tollbooth\Inbound\Doctrine\InboundSchema;
use Tollbooth\Inbound\Expectation\Expectations;
use Tollbooth\Inbound\Feed\ReceptionFeed;
use Tollbooth\Inbound\Files\FilePoller;
use Tollbooth\Inbound\Health\InboundSourceCheck;
use Tollbooth\Inbound\Mail\ImapConnector;
use Tollbooth\Inbound\Mail\MailboxConnectorInterface;
use Tollbooth\Inbound\Mail\MailboxPoller;
use Tollbooth\Inbound\Messenger\HandleReceptionHandler;
use Tollbooth\Inbound\Outcome\OutcomePublisher;
use Tollbooth\Inbound\Storage\ContentStoreInterface;
use Tollbooth\Inbound\Storage\DatabaseContentStore;
use Tollbooth\Inbound\Storage\FlysystemContentStore;
use Tollbooth\Inbound\Storage\RoutedContentStore;
use Tollbooth\Inbound\Suite\InboundRecurringTasks;
use Tollbooth\Inbound\Suite\InboundSignals;
use Tollbooth\Inbound\Suite\SuiteWorkflowStarter;
use Tollbooth\Inbound\Webhook\WebhookController;
use Tollbooth\Inbound\Webhook\WebhookRouteProvider;
use Tollbooth\Inbound\Webhook\WebhookVerification;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * @internal
 *
 * @phpstan-import-type InboundConfig from InboundConfiguration
 * @phpstan-import-type SourceConfig from Source
 */
final class InboundServices
{
    private const string LOCAL_FILESYSTEM = 'tollbooth.inbound.local_filesystem';
    public const string CHECK_PREFIX = 'tollbooth.inbound.check.';

    /**
     * What the configuration tree cannot check about a source: its cron schedule and the packages it needs.
     *
     * @param SourceConfig $source
     */
    public static function check(string $name, array $source): void
    {
        if (null !== $source['expect']['schedule']) {
            if (!class_exists(CronExpression::class)) {
                throw new \LogicException(\sprintf('The expectation of inbound source "%s" is a cron schedule: run "composer require dragonmantank/cron-expression".', $name));
            }
            if (!CronExpression::isValidExpression($source['expect']['schedule'])) {
                throw new \LogicException(\sprintf('The expectation of inbound source "%s" is not a valid cron expression: "%s".', $name, $source['expect']['schedule']));
            }
        }
        if ($source['outcomes']['enabled'] && !class_exists(DeferredOutcome::class)) {
            throw new \LogicException(\sprintf('Inbound source "%s" publishes outcomes: run "composer require sevj/switchyard-contracts:^1.3".', $name));
        }
    }

    /**
     * @param InboundConfig $config
     */
    public static function load(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!class_exists(Connection::class)) {
            throw new \LogicException('Tollbooth inbound stores its receptions with Doctrine DBAL. Run "composer require doctrine/dbal", or disable tollbooth.inbound.');
        }
        // Flysystem only for what needs it: a source whose contents are files, or that reads a partner's storage.
        $flysystem = interface_exists(\League\Flysystem\FilesystemOperator::class);
        $needsFlysystem = [] !== array_filter($config['sources'], static fn (array $source): bool => 'database' !== $source['contents'] || 'files' === $source['channel']);
        if ($needsFlysystem && !$flysystem) {
            throw new \LogicException('Tollbooth inbound keeps raw contents with Flysystem. Run "composer require league/flysystem", give every source "contents: database", or disable tollbooth.inbound.');
        }

        $services = $container->services();
        $connection = $config['connection'];

        $handlers = [];
        $readers = [];
        $verifiers = [];
        $webhooks = [];
        $storages = [];
        foreach ($config['sources'] as $name => $source) {
            self::check($name, $source);
            if (null !== $source['storage']) {
                $storages[$source['storage']] = service($source['storage']);
            }
            if (null !== $source['handler']) {
                $handlers[$source['handler']] = service($source['handler']);
            }
            if ($source['outcomes']['enabled'] && null !== $source['outcomes']['reader']) {
                $readers[$source['outcomes']['reader']] = service($source['outcomes']['reader']);
            }
            if (null !== $source['verify']['service']) {
                $verifiers[$source['verify']['service']] = service($source['verify']['service']);
            }
            if ('webhook' === $source['channel'] && null !== $source['path']) {
                $webhooks[$name] = $source['path'];
            }
        }
        $container->parameters()->set(WebhookRouteProvider::PATHS_PARAMETER, $webhooks);

        $services->set(SourceRegistry::class)
            ->args([$config['sources'], $config['retention']['content'], $config['retention']['receptions']]);

        $services->set(DoctrineReceptionStore::class)
            ->args([service(str_contains($connection, '.') ? $connection : 'doctrine.dbal.'.$connection.'_connection'), $config['table_prefix'], array_map('strval', array_keys($config['sources']))])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(ReceptionStoreInterface::class, DoctrineReceptionStore::class);
        $services->set(InboundSchema::class)
            ->args([service(str_contains($connection, '.') ? $connection : 'doctrine.dbal.'.$connection.'_connection'), $config['table_prefix']])
            ->tag('switchyard.schema');

        $services->set(DatabaseContentStore::class)
            ->args([service(str_contains($connection, '.') ? $connection : 'doctrine.dbal.'.$connection.'_connection'), $config['table_prefix']]);
        if ($flysystem) {
            if (null === $config['storage']) {
                $services->set(self::LOCAL_FILESYSTEM, Filesystem::class)
                    ->args([inline_service(LocalFilesystemAdapter::class)->args([$config['local_directory']])]);
            }
            $services->set(FlysystemContentStore::class)
                ->args([service($config['storage'] ?? self::LOCAL_FILESYSTEM)]);
        }
        $services->set(RoutedContentStore::class)
            ->args([service(DatabaseContentStore::class), $flysystem ? service(FlysystemContentStore::class) : null]);
        $services->alias(ContentStoreInterface::class, RoutedContentStore::class);

        $services->set(ReceptionHandling::class)
            ->args([
                service(ReceptionStoreInterface::class),
                service(SourceRegistry::class),
                service(ContentStoreInterface::class),
                service_locator($handlers),
                service(SuiteWorkflowStarter::class)->nullOnInvalid(),
                service('clock')->nullOnInvalid(),
                service(InboundSignals::class)->nullOnInvalid(),
                service(OutcomePublisher::class)->nullOnInvalid(),
            ]);
        if (class_exists(DeferredOutcome::class)) {
            $services->set(OutcomePublisher::class)
                ->args([service_locator($readers), service('event_dispatcher')]);
        }
        if (interface_exists(AlertTypeProviderInterface::class)) {
            $services->set(InboundSignals::class)
                ->args([service(SourceRegistry::class), service('event_dispatcher')])
                ->tag('switchyard.alert_type_provider');
        }
        if (interface_exists(SchedulableTargetProviderInterface::class)) {
            $services->set(SuiteWorkflowStarter::class)
                ->args([tagged_iterator('switchyard.schedulable_target_provider')]);
        }
        // The pull sources, read in batches by a workflow step (switchyard-contracts ^1.4).
        if (interface_exists(ReceptionFeedInterface::class)) {
            $services->set(ReceptionFeed::class)
                ->args([service(SourceRegistry::class), service(ReceptionStoreInterface::class), service(ContentStoreInterface::class), service(ReceptionHandling::class), service('clock')->nullOnInvalid()])
                ->tag('switchyard.reception_feed')
                ->public();
        }
        $services->set(Receptions::class)
            ->args([service(ReceptionStoreInterface::class), service(ContentStoreInterface::class)])
            ->public();

        $messenger = interface_exists(MessageBusInterface::class);
        $services->set(ReceptionDispatcher::class)
            ->args([
                service_locator([ReceptionHandling::class => service(ReceptionHandling::class)]),
                $messenger ? service(MessageBusInterface::class)->nullOnInvalid() : null,
            ]);
        if ($messenger) {
            $services->set(HandleReceptionHandler::class)
                ->args([service(ReceptionHandling::class)])
                ->tag('messenger.message_handler');
        }

        $services->set(Receiver::class)
            ->args([service(ReceptionStoreInterface::class), service(ContentStoreInterface::class), service(ReceptionDispatcher::class), service('clock')->nullOnInvalid()]);

        $services->set(Pruner::class)
            ->args([service(ReceptionStoreInterface::class), service(SourceRegistry::class), service(ContentStoreInterface::class), service('clock')->nullOnInvalid()]);

        $services->set(WebhookVerification::class)
            ->args([service_locator($verifiers)]);
        $services->set(WebhookController::class)
            ->args([service(SourceRegistry::class), service(WebhookVerification::class), service(Receiver::class), service('clock')->nullOnInvalid()])
            ->tag('controller.service_arguments');
        $services->set(WebhookRouteProvider::class)
            ->args([$webhooks])
            ->tag(RouteProviderInterface::TAG);

        $services->set(FilePoller::class)
            ->args([service_locator($storages), service(Receiver::class), service(ReceptionStoreInterface::class), service('clock')->nullOnInvalid()]);
        $services->set(ImapConnector::class);
        $services->alias(MailboxConnectorInterface::class, ImapConnector::class);
        $services->set(MailboxPoller::class)
            ->args([service(MailboxConnectorInterface::class), service(Receiver::class), service(ReceptionStoreInterface::class)]);
        $services->set(Polling::class)
            ->args([
                service(SourceRegistry::class),
                [Channel::Files->value => service(FilePoller::class), Channel::Mailbox->value => service(MailboxPoller::class)],
                service(ReceptionStoreInterface::class),
                service('lock.factory')->nullOnInvalid(),
                service('clock')->nullOnInvalid(),
            ]);

        $services->set(Expectations::class)
            ->args([service(ReceptionStoreInterface::class), service('clock')->nullOnInvalid()]);
        foreach (array_keys($config['sources']) as $name) {
            $services->set(self::CHECK_PREFIX.$name, InboundSourceCheck::class)
                ->args([$name, service(SourceRegistry::class), service(ReceptionStoreInterface::class), service(Expectations::class), service('clock')->nullOnInvalid()])
                ->tag(HealthCheckInterface::TAG);
        }

        if (interface_exists(RecurringTaskProviderInterface::class)) {
            $services->set(InboundRecurringTasks::class)
                ->args([service(SourceRegistry::class)])
                ->tag('switchyard.recurring_task_provider');
        }

        if (class_exists(Application::class)) {
            $services->set(SetupCommand::class)->args([service(ReceptionStoreInterface::class)])->tag('console.command');
            $services->set(ReplayCommand::class)->args([service(ReceptionHandling::class)])->tag('console.command');
            $services->set(PruneCommand::class)->args([service(Pruner::class)])->tag('console.command');
            $services->set(ResumeCommand::class)->args([service(ReceptionStoreInterface::class), service(ReceptionDispatcher::class), service('clock')->nullOnInvalid()])->tag('console.command');
            $services->set(PollCommand::class)->args([service(Polling::class)])->tag('console.command');
        }
    }
}
