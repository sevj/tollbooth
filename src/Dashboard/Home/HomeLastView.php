<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Home;

/**
 * The last thing Tollbooth let in, for the calm sentence: an API call or an inbound reception.
 *
 * @internal
 */
final readonly class HomeLastView
{
    public const string CALL = 'call';
    public const string RECEPTION = 'reception';

    public function __construct(
        private string $kind,
        private string $label,
        private \DateTimeImmutable $at,
        private string $url,
    ) {
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function at(): \DateTimeImmutable
    {
        return $this->at;
    }

    public function url(): string
    {
        return $this->url;
    }
}
