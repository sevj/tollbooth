<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Home;

/**
 * What Tollbooth's home page says, in one sentence: something is failing, all is well, or nothing is declared.
 * A failure wins over the calm.
 *
 * @internal
 */
final readonly class HomeStatusView
{
    public const string FAILING = 'failing';
    public const string CALM = 'calm';
    public const string EMPTY = 'empty';

    /**
     * @param list<HomeProblemView> $problems
     */
    private function __construct(
        private string $state,
        private array $problems,
        private ?HomeLastView $last,
        private bool $apis,
        private bool $sources,
    ) {
    }

    /**
     * @param list<HomeProblemView> $problems in any order: they are sorted here, oldest first
     * @param list<HomeLastView>    $latest   the last call and the last reception, when there are some
     * @param bool                  $apis     whether the application declares an API
     * @param bool                  $sources  whether it declares an inbound source
     */
    public static function of(array $problems, array $latest, bool $apis, bool $sources): self
    {
        usort($problems, static fn (HomeProblemView $a, HomeProblemView $b): int => $a->at() <=> $b->at());

        $last = null;
        foreach ($latest as $candidate) {
            if (null === $last || $candidate->at() > $last->at()) {
                $last = $candidate;
            }
        }

        $state = match (true) {
            [] !== $problems => self::FAILING,
            !$apis && !$sources => self::EMPTY,
            default => self::CALM,
        };

        return new self($state, $problems, $last, $apis, $sources);
    }

    public function state(): string
    {
        return $this->state;
    }

    /**
     * @return list<HomeProblemView>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    /** When the first problem began. */
    public function failingSince(): ?\DateTimeImmutable
    {
        return ($this->problems[0] ?? null)?->at();
    }

    /** The screen the one button leads to: the one that lists the oldest problem. */
    public function screen(): ?string
    {
        return ($this->problems[0] ?? null)?->screen();
    }

    /** The latest of the last call and the last reception. */
    public function last(): ?HomeLastView
    {
        return $this->last;
    }

    /** What the calm sentence speaks of: `apis`, `sources` or `both`. */
    public function scope(): string
    {
        return match (true) {
            $this->apis && $this->sources => 'both',
            $this->sources => 'sources',
            default => 'apis',
        };
    }
}
