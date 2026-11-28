<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Access;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The dashboard's levels from the Switchyard suite's roles: viewer, operator (API keys) and suite admin
 * (rate limit plans).
 *
 * @internal
 *
 * @extends Voter<string, mixed>
 */
final class TollboothAccessVoter extends Voter
{
    public const string PREFIX = 'TOLLBOOTH_';

    private const array ROLES = [
        'TOLLBOOTH_VIEW' => ['ROLE_TOLLBOOTH_VIEWER', 'ROLE_TOLLBOOTH_OPERATOR', 'ROLE_SWITCHYARD_ADMIN'],
        'TOLLBOOTH_OPERATE' => ['ROLE_TOLLBOOTH_OPERATOR', 'ROLE_SWITCHYARD_ADMIN'],
        'TOLLBOOTH_ADMIN' => ['ROLE_SWITCHYARD_ADMIN'],
    ];

    public function __construct(private readonly AccessDecisionManagerInterface $decisions)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return isset(self::ROLES[$attribute]);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        foreach (self::ROLES[$attribute] as $role) {
            if ($this->decisions->decide($token, [$role])) {
                return true;
            }
        }

        return false;
    }
}
