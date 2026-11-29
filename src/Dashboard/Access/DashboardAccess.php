<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Access;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;

/**
 * @internal
 */
final readonly class DashboardAccess
{
    public const string OPEN = 'open';
    public const string ROLES = 'roles';

    private const array OPERATE = [Routes::KEY_NEW, Routes::KEY_ROTATE, Routes::KEY_PLAN, Routes::KEY_REVOKE, Routes::INBOUND_POLL, Routes::INBOUND_REPLAY, Routes::INBOUND_CONTENT];
    private const array ADMIN = [Routes::PLAN_NEW, Routes::PLAN_EDIT, Routes::PLAN_DELETE];

    public function __construct(
        private string $mode = self::OPEN,
        private ?AuthorizationCheckerInterface $authorization = null,
    ) {
    }

    public function can(string $level): bool
    {
        if (self::OPEN === $this->mode) {
            return true;
        }

        return null !== $this->authorization && $this->authorization->isGranted(TollboothAccessVoter::PREFIX.strtoupper($level));
    }

    public function __invoke(RequestEvent $event): void
    {
        if (self::OPEN === $this->mode || !$event->isMainRequest()) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');
        if (!\is_string($route) || !str_starts_with($route, Routes::PREFIX) || str_starts_with($route, Routes::LEGACY)) {
            return;
        }

        $level = \in_array($route, self::ADMIN, true) ? 'admin' : (\in_array($route, self::OPERATE, true) ? 'operate' : 'view');
        if (!$this->can($level)) {
            throw new AccessDeniedHttpException(\sprintf('The Tollbooth dashboard needs the %s level here.', $level));
        }
    }
}
