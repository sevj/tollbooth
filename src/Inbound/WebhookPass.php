<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Tollbooth\Core\Health\HealthCheckInterface;
use Tollbooth\Inbound\Attribute\Webhook;
use Tollbooth\Inbound\Expectation\Expectations;
use Tollbooth\Inbound\Health\InboundSourceCheck;
use Tollbooth\Inbound\Outcome\OutcomePublisher;
use Tollbooth\Inbound\Webhook\WebhookRouteProvider;
use Tollbooth\Inbound\Webhook\WebhookVerification;

/**
 * Turns each #[Webhook] handler into a webhook source, exactly as if it were declared under
 * tollbooth.inbound.sources: the same defaults and checks, the same route, health check and screens.
 *
 * @internal
 *
 * @phpstan-import-type SourceConfig from Source
 */
final class WebhookPass implements CompilerPassInterface
{
    public const string TAG = 'tollbooth.inbound.webhook';

    public function process(ContainerBuilder $container): void
    {
        $tagged = $container->findTaggedServiceIds(self::TAG);
        if ([] === $tagged) {
            return;
        }
        if (!$container->hasDefinition(SourceRegistry::class)) {
            throw new \LogicException(\sprintf('"%s" declares a webhook with #[Webhook]: enable tollbooth.inbound.', array_key_first($tagged)));
        }

        $registry = $container->getDefinition(SourceRegistry::class);
        /** @var array<string, SourceConfig> $sources */
        $sources = $registry->getArgument(0);
        /** @var array<string, string> $paths */
        $paths = $container->getDefinition(WebhookRouteProvider::class)->getArgument(0);
        $declared = [];
        foreach (array_keys($tagged) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass() ?? $id);
            $reflection = \is_string($class) ? $container->getReflectionClass($class) : null;
            if (null === $reflection) {
                throw new \LogicException(\sprintf('The class of the #[Webhook] service "%s" does not exist.', $id));
            }
            foreach ($reflection->getAttributes(Webhook::class) as $attribute) {
                $webhook = $attribute->newInstance();
                // A pull webhook is read in batches by a workflow step: the class only declares it.
                if (!$webhook->pull && !$reflection->implementsInterface(InboundHandlerInterface::class)) {
                    throw new \LogicException(\sprintf('%s declares a webhook with #[Webhook] but does not implement %s.', $reflection->getName(), InboundHandlerInterface::class));
                }
                $name = $webhook->nameFor($reflection->getName());
                if (isset($sources[$name])) {
                    throw new \LogicException(\sprintf('The inbound source "%s" is declared twice: %s.', $name, isset($declared[$name]) ? 'on '.$declared[$name].' and on '.$reflection->getName() : 'under tollbooth.inbound.sources and on '.$reflection->getName().' (give #[Webhook] a name)'));
                }
                try {
                    $source = $this->normalize($name, $webhook->source($id));
                } catch (InvalidConfigurationException $exception) {
                    throw new \LogicException(\sprintf('#[Webhook] on %s: %s', $reflection->getName(), $exception->getMessage()), previous: $exception);
                }
                InboundServices::check($name, $source);
                $path = (string) $source['path'];
                if (false !== ($other = array_search($path, $paths, true))) {
                    throw new \LogicException(\sprintf('#[Webhook] on %s takes the path "%s" of the inbound source "%s".', $reflection->getName(), $path, $other));
                }

                $sources[$name] = $source;
                $paths[$name] = $path;
                $declared[$name] = $reflection->getName();
                if (null !== $source['handler']) {
                    $this->register($container, ReceptionHandling::class, 3, $id);
                }
                if (null !== $source['verify']['service']) {
                    $this->register($container, WebhookVerification::class, 0, $source['verify']['service']);
                }
                if ($source['outcomes']['enabled'] && null !== $source['outcomes']['reader']) {
                    $this->register($container, OutcomePublisher::class, 0, $source['outcomes']['reader']);
                }
                $container->setDefinition(InboundServices::CHECK_PREFIX.$name, new Definition(InboundSourceCheck::class, [
                    $name,
                    new Reference(SourceRegistry::class),
                    new Reference(ReceptionStoreInterface::class),
                    new Reference(Expectations::class),
                    new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ]))->addTag(HealthCheckInterface::TAG);
            }
        }

        $registry->replaceArgument(0, $sources);
        $container->getDefinition(WebhookRouteProvider::class)->replaceArgument(0, $paths);
        $container->setParameter(WebhookRouteProvider::PATHS_PARAMETER, $paths);
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return SourceConfig
     */
    private function normalize(string $name, array $raw): array
    {
        /** @var array{sources: array<string, SourceConfig>} $config */
        $config = new Processor()->process(InboundConfiguration::node()->getNode(true), [['sources' => [$name => $raw]]]);

        return $config['sources'][$name];
    }

    /**
     * Adds a service to the locator a definition takes as its argument $index.
     */
    private function register(ContainerBuilder $container, string $definition, int $index, string $service): void
    {
        if (!$container->hasDefinition($definition)) {
            return;
        }
        $definition = $container->getDefinition($definition);
        $locator = $definition->getArgument($index);
        $values = $locator instanceof ServiceLocatorArgument ? $locator->getValues() : [];
        $values[$service] = new Reference($service);
        $definition->replaceArgument($index, new ServiceLocatorArgument($values));
    }
}
