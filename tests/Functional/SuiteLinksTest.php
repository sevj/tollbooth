<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Switchyard\Contracts\Link\Link;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Dashboard\Suite\TollboothLinkReferences;
use Tollbooth\Dashboard\Suite\TollboothLinks;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Tests\Fixtures\Inbound\AckReader;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\TestKernel;

final class SuiteLinksTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory(), TestKernel::partnerDirectory()]);
        self::bootKernel(['environment' => 'inbound', 'debug' => false]);
        $store = self::getContainer()->get(ReceptionStoreInterface::class);
        self::assertInstanceOf(ReceptionStoreInterface::class, $store);
        $store->setup();
    }

    #[Test]
    public function theSourcesDeclareWhoDeliversToThemWhatTheyStartAndWhatTheyAnswer(): void
    {
        $keys = array_map(static fn (Link $link): string => $link->key(), iterator_to_array($this->links()->links(), false));

        self::assertContains('partner:bank|delivers|tollbooth:source:payments', $keys);
        self::assertContains('partner:carrier|delivers|tollbooth:source:carrier', $keys, 'A source without a partner is its own partner.');
        self::assertContains('tollbooth:source:orders|starts|fluxx:workflow:orders_import', $keys);
        self::assertContains('tollbooth:source:acks|answers|signalbox:channel:warehouse', $keys, 'Outcomes of files answer the file channel of the same partner.');
        self::assertContains('tollbooth:source:deliveries|answers|product:signalbox', $keys);
    }

    #[Test]
    public function aHandlerOrAReaderStartsTheLinksOfItsSources(): void
    {
        $origins = static fn (string $class): array => array_map('strval', iterator_to_array(self::links()->origins($class), false)); // @phpstan-ignore argument.type

        self::assertContains('tollbooth:source:payments', $origins(RecordingHandler::class));
        self::assertSame(['tollbooth:source:acks'], $origins(AckReader::class));
        self::assertSame([], $origins(self::class));
    }

    #[Test]
    public function sourcesAndApisResolveWithoutALoggedInUser(): void
    {
        $references = self::getContainer()->get(TollboothLinkReferences::class);
        self::assertInstanceOf(TollboothLinkReferences::class, $references);

        self::assertSame('/switchyard/tollbooth/inbound/sources/payments', $references->resolve(ObjectReference::fromString('tollbooth:source:payments'))?->url);
        self::assertNull($references->resolve(ObjectReference::fromString('tollbooth:source:renamed')));
        self::assertNull($references->resolve(ObjectReference::fromString('tollbooth:api:nowhere')));
    }

    #[Test]
    public function nothingReceivedIsNoActivity(): void
    {
        self::assertSame([], iterator_to_array($this->links()->activity(new \DateTimeImmutable('-1 hour')), false));
    }

    private static function links(): TollboothLinks
    {
        $links = self::getContainer()->get(TollboothLinks::class);
        self::assertInstanceOf(TollboothLinks::class, $links);

        return $links;
    }
}
