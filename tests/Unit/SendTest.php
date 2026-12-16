<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;

/** send(), message() and setSettings(): rules communications.recipient, sealing, queue, marketing, audit. */
final class SendTest extends QueueTestCase
{
    public function testASendIsSealedQueuedAndNeverReachesAProvider(): void
    {
        $m = $this->queue->send($this->app, self::email(), self::key());

        self::assertSame('queued', $m['status']);
        self::assertMatchesRegularExpression('/^msg_[0-9A-HJKMNP-TV-Z]{26}$/', $m['message_id']);
        self::assertSame('SILO-MAIL', $m['silo_id']);
        self::assertSame('t***@e***.za', $m['recipient_masked'], 'masked from the normalised address');
        self::assertMatchesRegularExpression('/^hmac-sha256:[0-9a-f]{64}$/', $m['recipient_fingerprint']);
        self::assertSame(0, $m['attempts']);
        foreach (['key_id', 'sealed', 'admitted_at', 'claimed_at', 'recipient', 'content'] as $internal) {
            self::assertArrayNotHasKey($internal, $m);
        }
        $row = $this->row($m);
        self::assertSame('k1', $row['key_id']);
        foreach (['thandi@example.co.za', 'Thandi@Example.co.za', '482913', 'Your code'] as $plain) {
            self::assertStringNotContainsString($plain, $row['sealed'], 'recipient and content exist only sealed');
            self::assertStringNotContainsString($plain, json_encode(array_diff_key($row, ['sealed' => 1])));
        }
        self::assertSame([], $this->email->sent, 'queued, not sent');
        self::assertSame([], $this->work->events, 'no event at queue time');
        self::assertSame(['SEND'], $this->auditActions());
        self::assertStringNotContainsString('example', json_encode($this->work->audit), 'audit carries no recipient');
        $policy = $this->authorizer->requests[0];
        self::assertSame(['SEND', 'message'], [$policy->action, $policy->resourceType]);
        self::assertSame(['channel' => 'email', 'category' => 'transactional', 'purpose' => 'sign_in_code', 'recipient_kind' => 'address'], $policy->attributes);
    }

    public function testTheSameRecipientHasTheSameFingerprintHoweverItIsWritten(): void
    {
        $a = $this->queue->send($this->app, self::email(['recipient' => ' THANDI@example.CO.ZA ']), self::key());
        $b = $this->queue->send($this->app, self::email(), self::key());
        $c = $this->queue->send($this->app, self::email(['recipient' => 'sipho@example.co.za']), self::key());
        self::assertSame($a['recipient_fingerprint'], $b['recipient_fingerprint']);
        self::assertNotSame($a['recipient_fingerprint'], $c['recipient_fingerprint']);
    }

    public function testAReplayReturnsTheFirstMessageAndADifferentRequestUnderTheKeyConflicts(): void
    {
        $key = self::key('replay');
        $first = $this->queue->send($this->app, self::email(), $key);
        self::assertSame($first, $this->queue->send($this->app, self::email(), $key));
        self::assertCount(1, $this->records->rows);
        self::assertSame(['SEND'], $this->auditActions(), 'a replay is not a second send');

        foreach ([self::email(['recipient' => 'sipho@example.co.za']), self::email(['content' => ['subject' => 'Your code', 'text' => 'Your code is 000000.', 'html' => null]])] as $other) {
            try {
                $this->queue->send($this->app, $other, $key);
                self::fail('a different request under the same key');
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::IdempotencyConflict, $e->errorCode);
            }
        }
        self::assertCount(1, $this->records->rows);
    }

    public function testTheRequestHashIsKeyedSoItRevealsNothing(): void
    {
        $this->queue->send($this->app, self::email(), self::key());
        $stored = reset($this->records->requests)['request_hash'];
        $plain = 'sha256:' . hash('sha256', \SiloKit\Contracts\Json\CanonicalJson::encode(['request' => array_diff_key(self::email(), ['recipient' => 1]), 'recipient' => 'thandi@example.co.za']));
        self::assertNotSame($plain, $stored);
        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $stored);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function invalidRequests(): iterable
    {
        yield 'marketing' => [self::email(['category' => 'marketing'])];
        yield 'unknown channel' => [self::email(['channel' => 'push'])];
        yield 'unknown field' => [self::email(['template' => 'welcome'])];
        yield 'bad purpose' => [self::email(['purpose' => 'Sign In'])];
        yield 'bad email' => [self::email(['recipient' => 'not-an-address'])];
        yield 'sms to a local number' => [self::sms(['recipient' => '0821234589'])];
        yield 'email content on sms' => [self::sms(['content' => ['subject' => 'x', 'text' => 'y']])];
        yield 'no subject' => [self::email(['content' => ['text' => 'y']])];
        yield 'subject too long' => [self::email(['content' => ['subject' => str_repeat('a', 201), 'text' => 'y']])];
        yield 'sms too long' => [self::sms(['content' => ['text' => str_repeat('a', 1601)]])];
        yield 'empty text' => [self::sms(['content' => ['text' => '']])];
        yield 'offset timestamp' => [self::email(['expires_at' => '2026-12-04T12:00:00+02:00'])];
        yield 'expires in the past' => [self::email(['expires_at' => '2026-12-04T09:59:59Z'])];
        yield 'bad subject ref' => [self::sms(['subject_ref' => ['ref_type' => 'Order', 'ref_id' => '1']])];
        yield 'non-canonical locale' => [self::sms(['locale' => 'zu-za'])];
        yield 'locale with an extension' => [self::sms(['locale' => 'en-US-u-ca-buddhist'])];
        yield 'locale not a string' => [self::sms(['locale' => ['zu']])];
    }

    /** @param array<string, mixed> $request */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRequests')]
    public function testInvalidRequestsAreRefusedBeforeAnythingIsStored(array $request): void
    {
        try {
            $this->queue->send($this->app, $request, self::key());
            self::fail('accepted');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
            self::assertStringNotContainsString('example', $e->getMessage());
            self::assertStringNotContainsString('0821234589', $e->getMessage());
        }
        self::assertSame([], $this->records->rows);
        self::assertSame([], $this->authorizer->requests);
    }

    public function testADeniedSendStoresNothing(): void
    {
        $this->authorizer->deny = ['SEND'];
        try {
            $this->queue->send($this->app, self::sms(), self::key());
            self::fail('sent without SEND');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
        }
        self::assertSame([], $this->records->rows);
        self::assertSame([], $this->records->requests);
    }

    public function testTheLocaleTheTextWasRenderedInIsRecordedUnsealed(): void
    {
        $m = $this->queue->send($this->app, self::sms(['locale' => 'zu-ZA']), self::key());
        self::assertSame('zu-ZA', $m['locale']);
        self::assertSame('zu-ZA', $this->row($m)['locale']);
        self::assertSame('zu-ZA', $this->queue->message($this->app, \SiloKit\Contracts\Identifier\Id::of(\SiloKit\Contracts\Identifier\IdType::Message, $m['message_id']))['locale']);

        self::assertNull($this->queue->send($this->app, self::sms(), self::key())['locale'], 'optional: null when not given');
        self::assertNull($this->queue->send($this->app, self::sms(['locale' => null]), self::key())['locale']);
    }

    public function testAnSmsIsMaskedAndCarriesItsSubjectAndExpiry(): void
    {
        $m = $this->queue->send($this->app, self::sms(['expires_at' => '2026-12-04T10:05:00Z']), self::key());
        self::assertSame('+27*******89', $m['recipient_masked']);
        self::assertSame(['ref_type' => 'order', 'ref_id' => '1042'], $m['subject_ref']);
        self::assertSame('2026-12-04T10:05:00Z', $m['expires_at']);
    }

    public function testMessageReadsTheRecordUnderPolicy(): void
    {
        $m = $this->queue->send($this->app, self::sms(), self::key());
        self::assertSame($m, $this->queue->message($this->app, Id::of(IdType::Message, $m['message_id'])));
        self::assertSame('READ', end($this->authorizer->requests)->action);

        try {
            $this->queue->message($this->app, Id::generate(IdType::Message));
            self::fail('found a message that does not exist');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ResourceNotFound, $e->errorCode);
        }
        $this->authorizer->deny = ['READ'];
        $this->expectException(SiloKitException::class);
        $this->queue->message($this->app, Id::of(IdType::Message, $m['message_id']));
    }

    public function testSettingsAreValidatedAuditedAndReplayed(): void
    {
        $key = self::key('settings');
        $s = ['daily_cap' => 3, 'retention_days' => 30, 'reason' => 'Tighter cap for the pilot.'];
        self::assertSame($s, $this->queue->setSettings($this->app, $s, $key));
        self::assertSame($s, $this->queue->setSettings($this->app, $s, $key));
        self::assertSame($s, $this->records->settingsRow);
        self::assertSame(['CONFIGURE'], $this->auditActions());
        self::assertSame(['daily_cap' => 10, 'retention_days' => 90], $this->work->audit[0]['before'], 'the defaults it replaced');
        self::assertSame('communication_settings', $this->authorizer->requests[0]->resourceType);

        foreach ([['daily_cap' => 0] + $s, ['daily_cap' => 1001] + $s, ['retention_days' => 0] + $s, ['reason' => ' '] + $s, ['daily_cap' => '3'] + $s,
            ['extra' => 1] + $s, array_diff_key($s, ['reason' => 1])] as $bad) {
            try {
                $this->queue->setSettings($this->app, $bad, self::key());
                self::fail('accepted ' . json_encode($bad));
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
            }
        }
        try {
            $this->queue->setSettings($this->app, ['daily_cap' => 4] + $s, $key);
            self::fail('different settings under one key');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::IdempotencyConflict, $e->errorCode);
        }
    }
}
