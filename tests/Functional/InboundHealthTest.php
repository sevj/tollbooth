<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Health\CheckOutcome;
use Tollbooth\Health\HealthRunner;
use Tollbooth\Inbound\Health\InboundSourceCheck;
use Tollbooth\Inbound\Polling;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\TestKernel;

final class InboundHealthTest extends FunctionalTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory(), TestKernel::partnerDirectory()]);
        RecordingHandler::$handled = [];
        $this->client = self::createClient(['environment' => 'inbound', 'debug' => false]);
        $store = self::getContainer()->get(ReceptionStoreInterface::class);
        self::assertInstanceOf(ReceptionStoreInterface::class, $store);
        $store->setup();
    }

    #[Test]
    public function aSourceExpectedEverySixHoursGoesLateThenMissing(): void
    {
        self::assertSame(HealthStatus::Warning, $this->check('carrier')->status);
        self::assertStringContainsString('Nothing received yet from carrier', $this->check('carrier')->summary);

        $this->carrier('{"id":"evt_h1"}');
        self::assertSame(HealthStatus::Ok, $this->check('carrier')->status);

        $this->clock()->modify('+6 hours 20 minutes');
        self::assertSame(HealthStatus::Warning, $this->check('carrier')->status);

        $this->clock()->modify('+20 minutes');
        $missing = $this->check('carrier');
        self::assertSame(HealthStatus::Critical, $missing->status);
        self::assertStringContainsString('Nothing received from carrier for 6 h', $missing->summary);
    }

    #[Test]
    public function aFileDueByEightOnWeekdaysIsMissingAfterItsGraceThenOnTimeOnceReceived(): void
    {
        $missing = $this->check('warehouse');
        self::assertSame(HealthStatus::Critical, $missing->status);
        self::assertStringContainsString('Nothing received from warehouse for Wed 25 Nov 08:00', $missing->summary);
        self::assertStringContainsString('expires in 9 days', $missing->summary);
        self::assertStringContainsString('Never polled', $missing->summary);

        $file = TestKernel::partnerDirectory().'/out/orders_9.csv';
        new Filesystem()->dumpFile($file, "id\n9\n");
        touch($file, $this->clock()->now()->getTimestamp() - 300);
        $polling = self::getContainer()->get(Polling::class);
        self::assertInstanceOf(Polling::class, $polling);
        $polling->poll('warehouse');

        $onTime = $this->check('warehouse');
        self::assertSame(HealthStatus::Warning, $onTime->status);
        self::assertSame('The access warehouse gave us expires in 9 days (2026-12-05).', $onTime->summary);

        $this->clock()->modify('+20 minutes');
        self::assertStringContainsString('Not polled since 2026-11-25 14:02', $this->check('warehouse')->summary);
    }

    #[Test]
    public function aBurstOfRefusedDeliveriesIsCritical(): void
    {
        for ($i = 0; $i < InboundSourceCheck::REJECTED_PER_HOUR; ++$i) {
            $this->client->request('POST', '/hooks/carrier', server: ['HTTP_X_SIGNATURE' => 'sha256=old-secret'], content: '{"id":"x'.$i.'"}');
        }

        $check = $this->check('carrier');
        self::assertSame(HealthStatus::Critical, $check->status);
        self::assertStringContainsString('5 deliveries refused in the last hour: did carrier change its secret?', $check->summary);
    }

    private function check(string $source): CheckOutcome
    {
        $runner = self::getContainer()->get(HealthRunner::class);
        self::assertInstanceOf(HealthRunner::class, $runner);
        foreach ($runner->run(false)->checks as $check) {
            if ('inbound.'.$source === $check->name) {
                return $check;
            }
        }
        self::fail('No health check for source '.$source);
    }

    private function carrier(string $body): void
    {
        $this->client->request('POST', '/hooks/carrier', server: ['HTTP_X_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, 'carrier-secret')], content: $body);
    }

    private function clock(): MockClock
    {
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }
}
