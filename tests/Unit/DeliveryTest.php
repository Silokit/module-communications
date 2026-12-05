<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use SiloKit\Communications\MessageQueue;
use SiloKit\Communications\Sealer;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;

/** deliverDue() and purgeClosed(): rules communications.queue, cap, expiry, retry, retention, transport. */
final class DeliveryTest extends QueueTestCase
{
    public function testTheWorkerSendsOutsideAnyUnitOfWorkAndErasesTheSealedPart(): void
    {
        $m = $this->queue->send($this->app, self::email(), self::key());
        self::assertSame(1, $this->queue->deliverDue($this->app));

        self::assertCount(1, $this->email->sent);
        self::assertFalse($this->email->calledInsideWork, 'no provider call inside a unit of work');
        $out = $this->email->sent[0];
        self::assertSame('thandi@example.co.za', $out->recipient->value());
        self::assertSame(['subject' => 'Your code', 'text' => 'Your code is 482913.', 'html' => null], $out->content);
        self::assertSame($m['message_id'], $out->messageId->value);

        $row = $this->row($m);
        self::assertSame(['sent', 1, 'scripted', 'prov-1'], [$row['status'], $row['attempts'], $row['provider'], $row['provider_message_id']]);
        self::assertSame('2026-12-04T10:00:00Z', $row['sent_at']);
        self::assertSame($row['sent_at'], $row['closed_at']);
        self::assertNull($row['sealed'], 'erased when the message closes');
        self::assertSame('2026-12-04T10:00:00Z', $row['admitted_at']);

        self::assertSame(['MessageSent'], $this->work->eventTypes());
        $event = $this->work->events[0];
        self::assertSame(['message_id' => $m['message_id'], 'channel' => 'email', 'category' => 'transactional', 'purpose' => 'sign_in_code',
            'subject_ref' => null, 'attempts' => 1], $event->data);
        self::assertSame(['SEND'], $this->auditActions(), 'a delivery is recorded on the message, not audited');
        self::assertSame('DELIVER', $this->authorizer->requests[1]->action);
        self::assertSame(0, $this->queue->deliverDue($this->app), 'nothing left');
    }

    public function testAFailureRetriesWithBackoffThenSends(): void
    {
        $m = $this->queue->send($this->app, self::sms(), self::key());
        $this->sms->failNext = 1;
        self::assertSame(1, $this->queue->deliverDue($this->app));
        $row = $this->row($m);
        self::assertSame(['retrying', 1, '2026-12-04T10:04:00Z'], [$row['status'], $row['attempts'], $row['next_attempt_at']]);
        self::assertNotNull($row['sealed']);
        self::assertSame([], $this->work->events);

        $this->clock->set('2026-12-04T10:03:59Z');
        self::assertSame(0, $this->queue->deliverDue($this->app), 'not due yet');
        $this->clock->set('2026-12-04T10:04:00Z');
        self::assertSame(1, $this->queue->deliverDue($this->app));
        $row = $this->row($m);
        self::assertSame(['sent', 2], [$row['status'], $row['attempts']]);
        self::assertSame('2026-12-04T10:00:00Z', $row['admitted_at'], 'admitted once, at the first claim');
        self::assertSame(2, $this->work->events[0]->data['attempts']);
    }

    public function testFiveFailuresGiveUpAndTheReasonNeverCarriesTheRecipient(): void
    {
        $m = $this->queue->send($this->app, self::sms(), self::key());
        $this->sms->failNext = 5;
        $this->sms->failText = 'rejected +27821234589';
        $delays = [];
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(1, $this->queue->deliverDue($this->app));
            $row = $this->row($m);
            if ($row['status'] === 'retrying') {
                $delays[] = Ts::diff($this->clock->at->toString(), $row['next_attempt_at']);
                $this->clock->set($row['next_attempt_at']);
            }
        }
        self::assertSame([240, 480, 960, 1920], $delays);
        $row = $this->row($m);
        self::assertSame(['given_up', 5], [$row['status'], $row['attempts']]);
        self::assertNull($row['sealed']);
        self::assertNull($row['next_attempt_at']);
        self::assertSame(['SEND', 'GIVE_UP'], $this->auditActions());
        self::assertSame('rejected +27*******89', $this->work->audit[1]['reason']);
        self::assertSame(['MessageClosed'], $this->work->eventTypes());
        self::assertSame('given_up', $this->work->events[0]->data['status']);
        self::assertSame(0, $this->queue->deliverDue($this->app));
    }

    public function testAnExpiredMessageClosesWithoutASend(): void
    {
        $m = $this->queue->send($this->app, self::email(['expires_at' => '2026-12-04T10:05:00Z']), self::key());
        $this->clock->set('2026-12-04T10:05:00Z');
        self::assertSame(1, $this->queue->deliverDue($this->app));
        $row = $this->row($m);
        self::assertSame(['expired', 0], [$row['status'], $row['attempts']]);
        self::assertNull($row['sealed']);
        self::assertSame([], $this->email->sent);
        self::assertSame(['MessageClosed'], $this->work->eventTypes());
        self::assertSame(['SEND'], $this->auditActions(), 'expiry is not audited');
    }

    public function testARetryThatOutlivesItsExpiryCloses(): void
    {
        $m = $this->queue->send($this->app, self::email(['expires_at' => '2026-12-04T10:02:00Z']), self::key());
        $this->email->failNext = 1;
        $this->queue->deliverDue($this->app);
        $this->clock->set('2026-12-04T10:04:00Z');
        $this->queue->deliverDue($this->app);
        self::assertSame('expired', $this->row($m)['status']);
        self::assertSame([], $this->email->sent);
    }

    public function testTheDailyCapSuppressesPerRecipientAndChannelAndResetsAtMidnightUtc(): void
    {
        $this->queue->setSettings($this->app, ['daily_cap' => 2, 'retention_days' => 90, 'reason' => 'Pilot cap.'], self::key());
        $ids = [];
        foreach ([self::email(), self::email(['recipient' => 'THANDI@example.co.za']), self::email(), self::email(['recipient' => 'sipho@example.co.za']),
            self::sms(['recipient' => '+27821234589'])] as $r) {
            $ids[] = $this->queue->send($this->app, $r, self::key())['message_id'];
        }
        self::assertSame(5, $this->queue->deliverDue($this->app));
        $status = fn (int $i): string => $this->records->rows[$ids[$i]]['status'];
        $thandi = array_count_values(array_map($status, [0, 1, 2]));
        ksort($thandi);
        self::assertSame(['sent' => 2, 'suppressed' => 1], $thandi, 'the same address however written; messages queued together have no fixed order');
        self::assertSame(['sent', 'sent'], [$status(3), $status(4)], 'another recipient; the same person by SMS');
        foreach ([0, 1, 2] as $i) {
            if ($status($i) === 'suppressed') {
                self::assertNull($this->records->rows[$ids[$i]]['admitted_at'], 'a suppressed message is not admitted');
            }
        }
        self::assertSame(1, array_count_values($this->auditActions())['SUPPRESS']);
        self::assertSame(['suppressed'], array_values(array_filter(array_map(static fn ($e) => $e->data['status'] ?? null, $this->work->events))));

        $this->clock->set('2026-12-04T23:59:59Z');
        $late = $this->queue->send($this->app, self::email(), self::key());
        $this->queue->deliverDue($this->app);
        self::assertSame('suppressed', $this->row($late)['status']);
        $this->clock->set('2026-12-05T00:00:00Z');
        $next = $this->queue->send($this->app, self::email(), self::key());
        $this->queue->deliverDue($this->app);
        self::assertSame('sent', $this->row($next)['status'], 'a new UTC day');
    }

    public function testARetryIsNotCountedAgainstTheCap(): void
    {
        $this->queue->setSettings($this->app, ['daily_cap' => 1, 'retention_days' => 90, 'reason' => 'One a day.'], self::key());
        $m = $this->queue->send($this->app, self::sms(), self::key());
        $this->sms->failNext = 1;
        $this->queue->deliverDue($this->app);
        $this->clock->set('2026-12-04T10:04:00Z');
        $this->queue->deliverDue($this->app);
        self::assertSame('sent', $this->row($m)['status']);
    }

    public function testATamperedOrUnopenableMessageIsDropped(): void
    {
        $tampered = $this->queue->send($this->app, self::sms(), self::key());
        $s = $this->records->rows[$tampered['message_id']]['sealed'];
        $s[30] = $s[30] === 'a' ? 'b' : 'a';
        $this->records->rows[$tampered['message_id']]['sealed'] = $s;
        $moved = $this->queue->send($this->app, self::sms(), self::key());
        $this->records->rows[$moved['message_id']]['purpose'] = 'other_purpose'; // the sealed part is bound to the purpose

        self::assertSame(2, $this->queue->deliverDue($this->app));
        self::assertSame([], $this->sms->sent);
        foreach ([$tampered, $moved] as $m) {
            self::assertSame('dropped', $this->row($m)['status']);
            self::assertNull($this->row($m)['sealed']);
        }
        self::assertSame(['SEND', 'SEND', 'DROP', 'DROP'], $this->auditActions());
    }

    public function testAMessageSealedUnderARetiredKeyIsDroppedAndARotatedKeyStillOpensOldMessages(): void
    {
        $old = $this->queue->send($this->app, self::sms(), self::key());
        $rotated = $this->queue([$this->sms], new Sealer(['k1' => self::SEAL_SECRET, 'k2' => str_repeat('n', 32)], 'k2'));
        $new = $rotated->send($this->app, self::sms(), self::key());
        self::assertSame('k2', $this->row($new)['key_id']);
        self::assertSame(2, $rotated->deliverDue($this->app));
        self::assertSame(['sent', 'sent'], [$this->row($old)['status'], $this->row($new)['status']]);

        $kept = $rotated->send($this->app, self::sms(), self::key());
        $retired = $this->queue([$this->sms], new Sealer(['k3' => str_repeat('m', 32)], 'k3'));
        $retired->deliverDue($this->app);
        self::assertSame('dropped', $this->row($kept)['status']);
    }

    public function testAMissingTransportCountsAsAFailedAttempt(): void
    {
        $emailOnly = $this->queue([$this->email]);
        $m = $emailOnly->send($this->app, self::sms(), self::key());
        $emailOnly->deliverDue($this->app);
        self::assertSame(['retrying', 1], [$this->row($m)['status'], $this->row($m)['attempts']]);
    }

    public function testAWorkerThatDiedMidSendIsRecoveredAfterTheLease(): void
    {
        $m = $this->queue->send($this->app, self::email(), self::key());
        $this->records->rows[$m['message_id']] = ['status' => 'sending', 'attempts' => 1, 'claimed_at' => '2026-12-04T10:00:00Z',
            'admitted_at' => '2026-12-04T10:00:00Z'] + $this->row($m);
        $this->clock->set('2026-12-04T10:09:59Z');
        self::assertSame(0, $this->queue->deliverDue($this->app), 'still within the lease');
        $this->clock->set('2026-12-04T10:10:01Z');
        self::assertSame(1, $this->queue->deliverDue($this->app));
        self::assertSame(['retrying', 1], [$this->row($m)['status'], $this->row($m)['attempts']], 'the lost send counts as a failed attempt');
        self::assertSame(600, MessageQueue::LEASE_SECONDS);
    }

    public function testTheWorkerStopsAtItsLimitAndNeedsDeliver(): void
    {
        foreach (range(1, 3) as $_) {
            $this->queue->send($this->app, self::sms(), self::key());
        }
        self::assertSame(2, $this->queue->deliverDue($this->app, 2));
        self::assertSame(1, $this->queue->deliverDue($this->app, 2));

        $this->queue->send($this->app, self::sms(), self::key());
        $this->authorizer->deny = ['DELIVER'];
        try {
            $this->queue->deliverDue($this->app);
            self::fail('delivered without DELIVER');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
        }
        self::assertCount(3, $this->sms->sent);
        $this->expectException(SiloKitException::class);
        $this->queue->deliverDue($this->app, 0);
    }

    public function testPurgeRemovesClosedRecordsPastRetentionOnly(): void
    {
        $this->queue->setSettings($this->app, ['daily_cap' => 10, 'retention_days' => 30, 'reason' => 'Thirty days.'], self::key());
        $sent = $this->queue->send($this->app, self::sms(), self::key());
        $this->queue->deliverDue($this->app);
        $this->clock->set('2027-01-03T10:00:00Z');
        $open = $this->queue->send($this->app, self::sms(), self::key());
        self::assertSame(0, $this->queue->purgeClosed($this->app), '30 days not yet past');
        $this->clock->set('2027-01-03T10:00:01Z');
        self::assertSame(1, $this->queue->purgeClosed($this->app));
        self::assertArrayNotHasKey($sent['message_id'], $this->records->rows);
        self::assertArrayHasKey($open['message_id'], $this->records->rows);

        $this->authorizer->deny = ['PURGE'];
        $this->expectException(SiloKitException::class);
        $this->queue->purgeClosed($this->app);
    }
}

/** @internal */
final class Ts
{
    public static function diff(string $from, string $to): int
    {
        return (new \DateTimeImmutable($to))->getTimestamp() - (new \DateTimeImmutable($from))->getTimestamp();
    }
}
