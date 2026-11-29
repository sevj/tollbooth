<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Inbound;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tollbooth\Inbound\Retention;
use Tollbooth\Inbound\Webhook\HmacSignature;

final class HmacSignatureTest extends TestCase
{
    #[Test]
    public function aPlainSignatureMatchesWithItsPrefixAndEncoding(): void
    {
        $hex = new HmacSignature('s3cret', prefix: 'sha256=');
        self::assertNull($hex->check('body', 'sha256='.hash_hmac('sha256', 'body', 's3cret'), 0));
        self::assertSame('signature prefix missing', $hex->check('body', hash_hmac('sha256', 'body', 's3cret'), 0));
        self::assertSame('signature mismatch', $hex->check('body!', 'sha256='.hash_hmac('sha256', 'body', 's3cret'), 0));
        self::assertSame('signature missing', $hex->check('body', null, 0));

        $base64 = new HmacSignature('s3cret', 'sha512', 'base64');
        self::assertNull($base64->check('body', base64_encode(hash_hmac('sha512', 'body', 's3cret', true)), 0));
    }

    #[Test]
    public function aTimestampedSignatureAcceptsAnyOfItsV1ValuesWithinTheTolerance(): void
    {
        $signature = new HmacSignature('whsec', scheme: 'timestamped', tolerance: 300);
        $valid = hash_hmac('sha256', '1000.payload', 'whsec');

        self::assertNull($signature->check('payload', 't=1000,v1=old,v1='.$valid, 1200));
        self::assertSame('timestamp outside the tolerance', $signature->check('payload', 't=1000,v1='.$valid, 1400));
        self::assertSame('timestamp missing', $signature->check('payload', 'v1='.$valid, 1000));
        self::assertSame('signature mismatch', $signature->check('other', 't=1000,v1='.$valid, 1000));
    }

    #[Test]
    public function retentionsAreReadInPlainWords(): void
    {
        self::assertSame(30 * 86400, Retention::seconds('30 days'));
        self::assertSame(12 * 3600, Retention::seconds('12 hours'));
        self::assertSame(604800, Retention::seconds('1 week'));

        $this->expectException(\InvalidArgumentException::class);
        Retention::seconds('a month');
    }
}
