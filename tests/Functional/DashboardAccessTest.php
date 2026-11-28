<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

final class DashboardAccessTest extends FunctionalTestCase
{
    public function testTheSuiteRolesDecideWhatEachUserReachesWhenAccessIsRoles(): void
    {
        $client = self::createClient(['environment' => 'roles']);
        $status = static function (string $user, string $path) use ($client): int {
            $client->request('GET', $path, server: ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => 'secret']);

            return $client->getResponse()->getStatusCode();
        };

        self::assertSame(200, $status('viewer', '/switchyard/tollbooth/default/map'));
        self::assertSame(403, $status('viewer', '/switchyard/tollbooth/default/consumers/keys/new'));
        self::assertNotSame(403, $status('operator', '/switchyard/tollbooth/default/consumers/keys/new'));
        self::assertSame(403, $status('operator', '/switchyard/tollbooth/default/configuration/plans/new'));
        self::assertNotSame(403, $status('admin', '/switchyard/tollbooth/default/configuration/plans/new'));
        self::assertSame(200, $status('admin', '/switchyard/tollbooth/default/map'));
        self::assertSame(403, $status('stranger', '/switchyard/tollbooth/default/map'));
    }
}
