<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Home;

use Switchyard\Ui\Chart\DayPulse;

/**
 * Tollbooth's day, as its home page tells it: a verdict (something is failing, all is well, or nothing is declared),
 * the calls and receptions of the day hour by hour, what needs someone and what just came in.
 *
 * @internal
 */
final readonly class HomeStatusView
{
    public const string FAILING = 'failing';
    public const string CALM = 'calm';
    public const string EMPTY = 'empty';

    /** The lines a list shows before its link to the full screen. */
    public const int LINES = 5;

    /**
     * @param list<HomeProblemView>                  $problems
     * @param list<HomeRowView>                      $rows
     * @param list<array{kind: string, url: string}> $links
     */
    private function __construct(
        private string $state,
        private array $problems,
        private DayPulse $pulse,
        private int $calls,
        private int $receptions,
        private bool $apis,
        private bool $sources,
        private array $rows,
        private array $links,
    ) {
    }

    /**
     * @param list<HomeProblemView>                  $problems   in any order: they are sorted here, oldest first
     * @param DayPulse                               $pulse      the API calls and the receptions of the day, together
     * @param int                                    $calls      the API calls of the day
     * @param int                                    $receptions the receptions of the day
     * @param bool                                   $apis       whether the application declares an API
     * @param bool                                   $sources    whether it declares an inbound source
     * @param list<HomeRowView>                      $rows       what came in last, in any order: the latest are kept here
     * @param list<array{kind: string, url: string}> $links      the screens that list everything: `calls` or `receptions`
     */
    public static function of(array $problems, DayPulse $pulse, int $calls, int $receptions, bool $apis, bool $sources, array $rows, array $links = []): self
    {
        usort($problems, static fn (HomeProblemView $a, HomeProblemView $b): int => $a->at() <=> $b->at());
        usort($rows, static fn (HomeRowView $a, HomeRowView $b): int => $b->at() <=> $a->at());

        $state = match (true) {
            [] !== $problems => self::FAILING,
            !$apis && !$sources => self::EMPTY,
            default => self::CALM,
        };

        return new self($state, $problems, $pulse, $calls, $receptions, $apis, $sources, \array_slice($rows, 0, self::LINES), $links);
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

    /**
     * The problems the page lists, the oldest first.
     *
     * @return list<HomeProblemView>
     */
    public function shownProblems(): array
    {
        return \array_slice($this->problems, 0, self::LINES);
    }

    /** When the first problem began. */
    public function failingSince(): ?\DateTimeImmutable
    {
        return ($this->problems[0] ?? null)?->at();
    }

    /** The screen the list leads to: the one that lists the oldest problem. */
    public function screen(): ?string
    {
        return ($this->problems[0] ?? null)?->screen();
    }

    public function pulse(): DayPulse
    {
        return $this->pulse;
    }

    public function calls(): int
    {
        return $this->calls;
    }

    public function receptions(): int
    {
        return $this->receptions;
    }

    /** What the page speaks of: `apis`, `sources` or `both`. */
    public function scope(): string
    {
        return match (true) {
            $this->apis && $this->sources => 'both',
            $this->sources => 'sources',
            default => 'apis',
        };
    }

    /**
     * Failures of the day while nothing is to handle: server errors under the alert threshold, or receptions
     * replayed since.
     */
    public function harmlessFailures(): int
    {
        return [] === $this->problems ? $this->pulse->failures() : 0;
    }

    /**
     * @return list<HomeRowView>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    /**
     * @return list<array{kind: string, url: string}>
     */
    public function links(): array
    {
        return $this->links;
    }
}
