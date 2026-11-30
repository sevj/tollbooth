<?php

declare(strict_types=1);

namespace Tollbooth\Auth\ApiKey;

final readonly class ApiKey
{
    /**
     * @param list<string> $scopes
     * @param list<string> $allowedIps
     * @param ?string      $api        the API (group) the key gives access to; a key without one is refused
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $hash,
        public array $scopes = [],
        public ?string $plan = null,
        public ?\DateTimeImmutable $expiresAt = null,
        public array $allowedIps = [],
        public ?\DateTimeImmutable $createdAt = null,
        public bool $test = false,
        public ?string $api = null,
    ) {
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return null !== $this->expiresAt && $this->expiresAt <= $now;
    }
}
