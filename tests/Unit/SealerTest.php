<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Communications\Sealer;
use SiloKit\Contracts\Communications\Recipient;

/** Rule communications.sealing: authenticated, bound to the message's fields and its Silo, rotatable. */
final class SealerTest extends TestCase
{
    private const MESSAGE = ['message_id' => 'msg_01JEXAMPLE0000000000000000', 'silo_id' => 'SILO-MAIL', 'channel' => 'sms', 'purpose' => 'order_ready',
        'expires_at' => null, 'key_id' => 'k1'];

    public function testItRoundTripsAndHidesThePlaintext(): void
    {
        $sealer = new Sealer(['k1' => str_repeat('s', 32)], 'k1');
        $sealed = $sealer->seal(self::MESSAGE, Recipient::of('sms', '+27821234589'), ['text' => 'Code 482913']);
        self::assertStringNotContainsString('482913', $sealed);
        self::assertStringNotContainsString('27821234589', $sealed);
        [$recipient, $content] = $sealer->open(self::MESSAGE, $sealed);
        self::assertSame('+27821234589', $recipient->value());
        self::assertSame(['text' => 'Code 482913'], $content);
        self::assertNotSame($sealed, $sealer->seal(self::MESSAGE, Recipient::of('sms', '+27821234589'), ['text' => 'Code 482913']), 'a fresh nonce each time');
    }

    public function testItDoesNotOpenWhenAnyBoundFieldOrTheSiloChanges(): void
    {
        $sealer = new Sealer(['k1' => str_repeat('s', 32)], 'k1');
        $sealed = $sealer->seal(self::MESSAGE, Recipient::of('sms', '+27821234589'), ['text' => 'x']);
        foreach (['message_id' => 'msg_01JEXAMPLE0000000000000001', 'silo_id' => 'SILO-OTHER', 'channel' => 'email', 'purpose' => 'other',
            'expires_at' => '2026-12-04T10:00:00Z'] as $field => $value) {
            self::assertNull($sealer->open([$field => $value] + self::MESSAGE, $sealed), $field);
        }
        self::assertNull($sealer->open(self::MESSAGE, substr($sealed, 0, -1)));
        self::assertNull($sealer->open(self::MESSAGE, 'short'));
        self::assertNull((new Sealer(['k1' => str_repeat('t', 32)], 'k1'))->open(self::MESSAGE, $sealed), 'another secret');
        self::assertNull((new Sealer(['k2' => str_repeat('s', 32)], 'k2'))->open(self::MESSAGE, $sealed), 'the key id is gone');
    }

    public function testItRefusesWeakOrMissingKeys(): void
    {
        foreach ([[['k1' => str_repeat('s', 31)], 'k1'], [['k1' => str_repeat('s', 32)], 'k2'], [['K 1' => str_repeat('s', 32)], 'K 1']] as [$secrets, $current]) {
            try {
                new Sealer($secrets, $current);
                self::fail('accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
