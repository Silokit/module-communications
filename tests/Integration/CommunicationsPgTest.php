<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Integration;

use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Communications\MessageQueue;
use SiloKit\Communications\Postgres\PgMessageRecords;
use SiloKit\Communications\Sealer;
use SiloKit\Communications\Tests\Doubles\Authorizer;
use SiloKit\Communications\Tests\Doubles\Contexts;
use SiloKit\Communications\Tests\Doubles\InMemoryMessageRecords;
use SiloKit\Communications\Tests\Doubles\ScriptedTransport;
use SiloKit\Communications\Tests\Doubles\Work;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

/**
 * Rules communications.* against the real Silo database: row-level security keeps each Silo's messages
 * apart, a message round-trips through bytea and timestamptz and still opens, the cap and the retry
 * schedule hold, and Silo migration 0001 refuses what the queue would never do.
 */
final class CommunicationsPgTest extends PgTestCase
{
    private ScriptedTransport $sms;
    private MessageQueue $queue;

    protected function setUp(): void
    {
        $this->sms = new ScriptedTransport('sms', new Work(new InMemoryMessageRecords())); // its Work is only the "inside a unit of work" probe
        $this->queue = new MessageQueue(self::work(), new Authorizer(), self::$clock, new PgMessageRecords(), new Sealer(['k1' => str_repeat('s', 32)], 'k1'),
            str_repeat('f', 32), [$this->sms]);
    }

    public function testAMessageIsSealedInTheDatabaseOpensAgainAndIsErasedWhenSent(): void
    {
        $app = Contexts::service('SILO-COMMS-A');
        $key = self::key();
        $m = $this->queue->send($app, self::sms(['expires_at' => '2026-12-04T11:00:00Z']), $key);
        // JSON objects are unordered and jsonb reorders keys: a replay has the same members, in canonical order.
        self::assertSame(CanonicalJson::encode($m), CanonicalJson::encode($this->queue->send($app, self::sms(['expires_at' => '2026-12-04T11:00:00Z']), $key)), 'replayed from communication_requests');
        $raw = self::$admin->query("SELECT encode(sealed, 'hex') AS s, recipient_masked FROM communication_messages WHERE message_id = '{$m['message_id']}'")->fetch();
        self::assertStringNotContainsString(bin2hex('821234589'), $raw['s']);
        self::assertSame('+27*******89', $raw['recipient_masked']);
        $requests = (string) self::$admin->query('SELECT string_agg(result::text, \'\') FROM communication_requests')->fetchColumn();
        self::assertStringNotContainsString('821234589', $requests);
        self::assertStringNotContainsString('Ready', $requests);

        self::assertSame(1, $this->queue->deliverDue($app));
        self::assertSame('+27821234589', $this->sms->sent[0]->recipient->value(), 'opened after the bytea and timestamptz round trip');
        $sent = $this->queue->message($app, Id::of(IdType::Message, $m['message_id']));
        self::assertSame(['sent', 1, 'scripted', 'prov-1'], [$sent['status'], $sent['attempts'], $sent['provider'], $sent['provider_message_id']]);
        self::assertNull(self::$admin->query("SELECT sealed FROM communication_messages WHERE message_id = '{$m['message_id']}'")->fetchColumn());
        self::assertSame(1, (int) self::$admin->query("SELECT count(*) FROM silokit_outbox_messages WHERE event->>'event_type' = 'MessageSent'")->fetchColumn());
    }

    public function testAnotherSiloSeesNothingAndDeliversNothing(): void
    {
        $m = $this->queue->send(Contexts::service('SILO-COMMS-B'), self::sms(), self::key());
        $other = Contexts::service('SILO-COMMS-C');
        try {
            $this->queue->message($other, Id::of(IdType::Message, $m['message_id']));
            self::fail('read across Silos');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ResourceNotFound, $e->errorCode);
        }
        self::assertSame(0, $this->queue->deliverDue($other));
        self::assertSame(0, $this->queue->purgeClosed($other));
    }

    public function testTheCapRetriesAndSettingsHoldInTheDatabase(): void
    {
        $app = Contexts::service('SILO-COMMS-D');
        $this->queue->setSettings($app, ['daily_cap' => 1, 'retention_days' => 1, 'reason' => 'One a day.'], self::key());
        $first = $this->queue->send($app, self::sms(), self::key());
        $this->sms->failNext = 1;
        self::assertSame(1, $this->queue->deliverDue($app, 1));
        $retrying = $this->queue->message($app, Id::of(IdType::Message, $first['message_id']));
        self::assertSame(['retrying', '2026-12-04T10:04:00Z'], [$retrying['status'], $retrying['next_attempt_at']]);

        $second = $this->queue->send($app, self::sms(), self::key());
        self::assertSame(1, $this->queue->deliverDue($app));
        self::assertSame('suppressed', $this->queue->message($app, Id::of(IdType::Message, $second['message_id']))['status'], 'the first was admitted today');

        self::$clock->set('2026-12-04T10:04:00Z');
        try {
            self::assertSame(1, $this->queue->deliverDue($app));
            self::assertSame('sent', $this->queue->message($app, Id::of(IdType::Message, $first['message_id']))['status']);
            self::$clock->set('2026-12-05T10:04:01Z');
            self::assertSame(2, $this->queue->purgeClosed($app));
        } finally {
            self::$clock->set('2026-12-04T10:00:00Z');
        }
    }

    public function testTheDatabaseRefusesWhatTheRulesForbid(): void
    {
        $app = Contexts::service('SILO-COMMS-E');
        $m = $this->queue->send($app, self::sms(['locale' => 'zu-ZA']), self::key());
        $id = $m['message_id'];
        self::assertSame('zu-ZA', $m['locale'], 'stored and read back (Silo migration 0002)');
        self::assertSame('zu-ZA', self::$admin->query("SELECT locale FROM communication_messages WHERE message_id = '{$id}'")->fetchColumn());
        foreach (["UPDATE communication_messages SET purpose = 'other' WHERE message_id = ?",
            "UPDATE communication_messages SET recipient_fingerprint = 'hmac-sha256:" . str_repeat('0', 64) . "' WHERE message_id = ?",
            "UPDATE communication_messages SET sealed = '\\x00' WHERE message_id = ?",
            "UPDATE communication_messages SET status = 'sent', sent_at = now(), closed_at = now(), provider = 'x', sealed = NULL WHERE message_id = ?",
            "UPDATE communication_messages SET status = 'given_up', closed_at = now() WHERE message_id = ?",
            "UPDATE communication_messages SET status = 'expired', closed_at = now() WHERE message_id = ?",
            "UPDATE communication_messages SET status = 'retrying' WHERE message_id = ?",
            "UPDATE communication_messages SET locale = 'en' WHERE message_id = ?",
            "UPDATE communication_messages SET locale = 'en-za' WHERE message_id = ?"] as $sql) {
            try {
                self::$admin->prepare($sql)->execute([$id]);
                self::fail("accepted: {$sql}");
            } catch (\PDOException $e) {
                self::assertSame('23514', $e->getCode(), $sql . ' ' . $e->getMessage());
            }
        }
        self::$admin->prepare("UPDATE communication_messages SET status = 'sending', attempts = 1 WHERE message_id = ?")->execute([$id]);
        try {
            self::$admin->prepare("UPDATE communication_messages SET status = 'queued' WHERE message_id = ?")->execute([$id]);
            self::fail('moved backwards');
        } catch (\PDOException $e) {
            self::assertSame('23514', $e->getCode());
        }
        try {
            self::$admin->prepare('UPDATE communication_messages SET attempts = 0 WHERE message_id = ?')->execute([$id]);
            self::fail('attempts went down');
        } catch (\PDOException $e) {
            self::assertSame('23514', $e->getCode());
        }
    }

    private static function sms(array $over = []): array
    {
        return $over + ['channel' => 'sms', 'category' => 'operational', 'purpose' => 'order_ready', 'recipient' => '+27821234589',
            'content' => ['text' => 'Ready.'], 'subject_ref' => ['ref_type' => 'order', 'ref_id' => '7'], 'expires_at' => null];
    }

    private static function key(): IdempotencyKey
    {
        return IdempotencyKey::of('pg-comms-' . bin2hex(random_bytes(8)));
    }
}
