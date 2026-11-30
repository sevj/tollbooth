<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Auth\Doctrine\DoctrineApiKeyStore;
use Tollbooth\Core\Metadata\Limit;
use Tollbooth\RateLimit\Doctrine\DoctrinePlanStore;
use Tollbooth\RateLimit\Plans;
use Tollbooth\Tests\Fixtures\TestKernel;

final class ApiKeyCommandTest extends FunctionalTestCase
{
    public function testStoringAKeyChecksItsNameAndPlan(): void
    {
        (new Filesystem())->remove(TestKernel::monitoringDatabase());
        (new Filesystem())->mkdir(\dirname(TestKernel::monitoringDatabase()));
        $kernel = self::bootKernel(['environment' => 'monitoring']);
        foreach ([DoctrineApiKeyStore::class, DoctrinePlanStore::class] as $store) {
            $service = self::getContainer()->get($store);
            self::assertTrue($service instanceof DoctrineApiKeyStore || $service instanceof DoctrinePlanStore);
            $service->setup();
        }
        $plans = self::getContainer()->get(Plans::class);
        self::assertInstanceOf(Plans::class, $plans);
        $plans->save('pro', Limit::parseAll(['600/minute'], 'plan'));
        $command = new CommandTester((new Application($kernel))->find('tollbooth:api-key:generate'));

        self::assertSame(Command::FAILURE, $command->execute(['name' => 'acme-erp', '--store' => true]));
        self::assertStringContainsString('A key gives access to one API: name it with --api. Known APIs: default.', $command->getDisplay());
        self::assertSame(Command::FAILURE, $command->execute(['name' => 'acme-erp', '--api' => 'shop', '--store' => true]));
        self::assertStringContainsString('There is no API "shop". Known APIs: default.', $command->getDisplay());

        self::assertSame(Command::FAILURE, $command->execute(['name' => 'acme-erp', '--api' => 'default', '--plan' => 'gold', '--store' => true]));
        self::assertStringContainsString('There is no plan "gold". Known plans: pro.', $command->getDisplay());

        self::assertSame(Command::SUCCESS, $command->execute(['name' => 'acme-erp', '--api' => 'default', '--plan' => 'pro', '--store' => true]));
        self::assertSame(Command::FAILURE, $command->execute(['name' => 'ACME-ERP', '--api' => 'default', '--store' => true]));
        self::assertStringContainsString('A key is already named "acme-erp".', $command->getDisplay());

        self::assertSame(Command::SUCCESS, $command->execute(['name' => 'sandbox', '--api' => 'default', '--test' => true]));
        self::assertStringContainsString('test: true', $command->getDisplay());
        self::assertStringContainsString('api: default', $command->getDisplay());
    }
}
