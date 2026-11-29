<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 *
 * @phpstan-import-type SourceConfig from Source
 */
final readonly class SourceRegistry
{
    /**
     * @var array<string, Source>
     */
    private array $sources;

    /**
     * @param array<string, SourceConfig> $sources
     */
    public function __construct(array $sources, string $contentRetention, string $receptionRetention)
    {
        $content = Retention::seconds($contentRetention);
        $receptions = Retention::seconds($receptionRetention);
        $built = [];
        foreach ($sources as $name => $config) {
            $built[$name] = Source::fromConfig($name, $config, $content, $receptions);
        }
        $this->sources = $built;
    }

    public function get(string $name): Source
    {
        return $this->sources[$name] ?? throw new \OutOfBoundsException(\sprintf('No inbound source "%s".', $name));
    }

    public function has(string $name): bool
    {
        return isset($this->sources[$name]);
    }

    /**
     * @return array<string, Source>
     */
    public function all(): array
    {
        return $this->sources;
    }

    /**
     * @return array<string, Source>
     */
    public function byChannel(Channel $channel): array
    {
        return array_filter($this->sources, static fn (Source $source): bool => $source->channel === $channel);
    }
}
