<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Inbound;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Tollbooth\Inbound\Attribute\Webhook;
use Tollbooth\Inbound\InboundConfiguration;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\SourceRegistry;
use Tollbooth\Inbound\Webhook\WebhookRouteProvider;
use Tollbooth\Inbound\WebhookPass;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\Inbound\RefundEventsHandler;

final class WebhookPassTest extends TestCase
{
    #[Test]
    public function theSourceIsNamedAfterItsHandler(): void
    {
        self::assertSame('refund_events', new Webhook('/x')->nameFor(RefundEventsHandler::class));
        self::assertSame('stripe', new Webhook('/x')->nameFor('App\\Inbound\\StripeHandler'));
        self::assertSame('http_events', new Webhook('/x')->nameFor('HTTPEvents'));
        self::assertSame('refunds', new Webhook('/x', name: 'refunds')->nameFor(RefundEventsHandler::class));
    }

    #[Test]
    public function theAttributeBecomesAWebhookSourceWithTheConfigurationDefaults(): void
    {
        $container = $this->container();
        $container->register(RefundEventsHandler::class, RefundEventsHandler::class)->addTag(WebhookPass::TAG);

        new WebhookPass()->process($container);

        /** @var array<string, array<string, mixed>> $sources */
        $sources = $container->getDefinition(SourceRegistry::class)->getArgument(0);
        self::assertSame(['existing', 'refund_events'], array_keys($sources));
        $source = $sources['refund_events'];
        self::assertSame(['webhook', '/hooks/refunds', 'bank', 'id', RefundEventsHandler::class], [$source['channel'], $source['path'], $source['partner'], $source['event_id'], $source['handler']]);
        self::assertSame(['every' => '2 hours', 'schedule' => null, 'grace' => '30 minutes', 'timezone' => 'UTC'], $source['expect']);
        self::assertSame(1048576, $source['max_body_size']);
        self::assertSame(['existing' => '/hooks/existing', 'refund_events' => '/hooks/refunds'], $container->getParameter(WebhookRouteProvider::PATHS_PARAMETER));
        $locator = $container->getDefinition(ReceptionHandling::class)->getArgument(3);
        self::assertInstanceOf(ServiceLocatorArgument::class, $locator);
        self::assertEquals([RecordingHandler::class => new Reference(RecordingHandler::class), RefundEventsHandler::class => new Reference(RefundEventsHandler::class)], $locator->getValues());
        self::assertTrue($container->hasDefinition('tollbooth.inbound.check.refund_events'));
    }

    #[Test]
    public function aHandlerMustImplementTheInterface(): void
    {
        $container = $this->container();
        $container->register(NotAHandler::class, NotAHandler::class)->addTag(WebhookPass::TAG);

        $this->expectExceptionMessage('does not implement Tollbooth\\Inbound\\InboundHandlerInterface');
        new WebhookPass()->process($container);
    }

    #[Test]
    public function aNameOrAPathCannotBeTakenTwice(): void
    {
        $container = $this->container(['refund_events' => '/hooks/other']);
        $container->register(RefundEventsHandler::class, RefundEventsHandler::class)->addTag(WebhookPass::TAG);
        try {
            new WebhookPass()->process($container);
            self::fail('The name is taken.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('The inbound source "refund_events" is declared twice', $exception->getMessage());
        }

        $container = $this->container(['existing' => '/hooks/refunds']);
        $container->register(RefundEventsHandler::class, RefundEventsHandler::class)->addTag(WebhookPass::TAG);
        $this->expectExceptionMessage('takes the path "/hooks/refunds" of the inbound source "existing"');
        new WebhookPass()->process($container);
    }

    #[Test]
    public function aPullWebhookOnlyDeclaresItsSource(): void
    {
        $container = $this->container();
        $container->register(PulledEvents::class, PulledEvents::class)->addTag(WebhookPass::TAG);

        new WebhookPass()->process($container);

        /** @var array<string, array<string, mixed>> $sources */
        $sources = $container->getDefinition(SourceRegistry::class)->getArgument(0);
        self::assertSame([true, null], [$sources['pulled_events']['pull'], $sources['pulled_events']['handler']]);
        $locator = $container->getDefinition(ReceptionHandling::class)->getArgument(3);
        self::assertInstanceOf(ServiceLocatorArgument::class, $locator);
        self::assertArrayNotHasKey(PulledEvents::class, $locator->getValues());
    }

    #[Test]
    public function aPullSourceHasNoHandlerNorWorkflowOfItsOwn(): void
    {
        $tree = InboundConfiguration::node()->getNode(true);
        foreach ([['handler' => RecordingHandler::class], ['workflow' => 'import']] as $own) {
            try {
                new Processor()->process($tree, [['sources' => ['orders' => ['channel' => 'webhook', 'path' => '/hooks/orders', 'pull' => true] + $own]]]);
                self::fail('pull with '.array_key_first($own));
            } catch (InvalidConfigurationException $exception) {
                self::assertStringContainsString('A pull source is read in batches by a workflow step', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function inboundMustBeEnabled(): void
    {
        $container = new ContainerBuilder();
        $container->register(RefundEventsHandler::class, RefundEventsHandler::class)->addTag(WebhookPass::TAG);

        $this->expectExceptionMessage('declares a webhook with #[Webhook]: enable tollbooth.inbound');
        new WebhookPass()->process($container);
    }

    /**
     * @param array<string, string> $webhooks the webhook sources already configured, by path
     */
    private function container(array $webhooks = ['existing' => '/hooks/existing']): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $sources = [];
        foreach ($webhooks as $name => $path) {
            $sources[$name] = ['channel' => 'webhook', 'path' => $path, 'handler' => RecordingHandler::class];
        }
        $container->setDefinition(SourceRegistry::class, new Definition(SourceRegistry::class, [$sources, '30 days', '90 days']));
        $container->setDefinition(WebhookRouteProvider::class, new Definition(WebhookRouteProvider::class, [$webhooks]));
        $container->setDefinition(ReceptionHandling::class, new Definition(ReceptionHandling::class, [null, null, null, new ServiceLocatorArgument([RecordingHandler::class => new Reference(RecordingHandler::class)])]));

        return $container;
    }
}

#[Webhook('/hooks/nothing')]
final class NotAHandler
{
}

#[Webhook('/hooks/pulled', pull: true)]
final class PulledEvents
{
}
