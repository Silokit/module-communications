<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Integration;

use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Communications\MessageQueue;
use SiloKit\Communications\Postgres\PgMessageRecords;
use SiloKit\Communications\Sealer;
use SiloKit\Communications\Tests\Doubles\Authorizer;
use SiloKit\Communications\Tests\Doubles\Contexts;
use SiloKit\Communications\Tests\Doubles\FakeConversations;
use SiloKit\Communications\Tests\Doubles\FakePersonPhones;
use SiloKit\Communications\Tests\Doubles\InMemoryMessageRecords;
use SiloKit\Communications\Tests\Doubles\ScriptedTransport;
use SiloKit\Communications\Tests\Doubles\ScriptedWhatsApp;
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

    public function testAMessageToAPersonKeepsTheirIdNotTheirPhoneAndFollowsANewNumber(): void
    {
        $app = Contexts::service('SILO-COMMS-P');
        $phones = new FakePersonPhones(new Work(new InMemoryMessageRecords()));
        $person = Id::generate(IdType::Person)->value;
        $phones->phones[$person] = '+27821234589';
        $phones->personas[] = $person;
        $queue = new MessageQueue(self::work(), new Authorizer(), self::$clock, new PgMessageRecords(), new Sealer(['k1' => str_repeat('s', 32)], 'k1'),
            str_repeat('f', 32), [$this->sms], [], null, static fn () => $phones);
        $request = ['channel' => 'sms', 'category' => 'operational', 'purpose' => 'order_ready', 'recipient_person_id' => $person,
            'content' => ['text' => 'ORD-1042 is READY.']];
        $key = self::key();
        $m = $queue->send($app, $request, $key);
        self::assertSame(CanonicalJson::encode($m), CanonicalJson::encode($queue->send($app, $request, $key)), 'replayed');
        $raw = self::$admin->query("SELECT recipient_person_id, recipient_masked, encode(sealed, 'escape') AS s FROM communication_messages WHERE message_id = '{$m['message_id']}'")->fetch();
        self::assertSame([$person, '+27*******89'], [$raw['recipient_person_id'], $raw['recipient_masked']]);
        self::assertStringNotContainsString('821234589', $raw['s']);

        foreach (["UPDATE communication_messages SET recipient_person_id = '" . Id::generate(IdType::Person)->value . "' WHERE message_id = ?",
            "UPDATE communication_messages SET recipient_person_id = NULL WHERE message_id = ?"] as $sql) {
            try {
                self::$admin->prepare($sql)->execute([$m['message_id']]);
                self::fail("accepted: {$sql}");
            } catch (\PDOException $e) {
                self::assertSame('23514', $e->getCode(), $sql . ' ' . $e->getMessage());
            }
        }

        $phones->phones[$person] = '+27831112277'; // a new number while queued
        self::assertSame(1, $queue->deliverDue($app));
        self::assertSame('+27831112277', $this->sms->sent[0]->recipient->value(), 'opened after the round trip, to the PERSON\'s phone now');
        $sent = $queue->message($app, Id::of(IdType::Message, $m['message_id']));
        self::assertSame(['sent', $person], [$sent['status'], $sent['recipient_person_id']]);
    }

    /** D68, rule communications.erasure: by PERSON id and by the fingerprints their messages recorded; open ones dropped. */
    public function testErasingAPersonErasesTheirRecipientsAndDropsTheirOpenMessages(): void
    {
        $app = Contexts::service('SILO-COMMS-E');
        $phones = new FakePersonPhones(new Work(new InMemoryMessageRecords()));
        $person = Id::generate(IdType::Person)->value;
        $phones->phones[$person] = '+27821234511';
        $phones->personas[] = $person;
        $queue = new MessageQueue(self::work(), new Authorizer(), self::$clock, new PgMessageRecords(), new Sealer(['k1' => str_repeat('s', 32)], 'k1'),
            str_repeat('f', 32), [$this->sms], [], null, static fn () => $phones);
        $sms = static fn (array $to): array => ['channel' => 'sms', 'category' => 'operational', 'purpose' => 'order_ready', 'content' => ['text' => 'Ready.']] + $to;
        $delivered = $queue->send($app, $sms(['recipient_person_id' => $person]), self::key());
        self::assertSame(1, $queue->deliverDue($app));
        $byAddress = $queue->send($app, $sms(['recipient' => '+27821234511', 'subject_ref' => null, 'expires_at' => null]), self::key());
        $queued = $queue->send($app, $sms(['recipient_person_id' => $person]), self::key());
        $someoneElse = $queue->send($app, $sms(['recipient' => '+27821234522', 'subject_ref' => null, 'expires_at' => null]), self::key());
        $oldPhone = $queue->send($app, $sms(['recipient' => '+27821234533', 'subject_ref' => null, 'expires_at' => null]), self::key());

        $eraser = new \SiloKit\Communications\CommunicationsPersonEraser($queue);
        $subject = new \SiloKit\Contracts\Identity\ErasureSubject(Id::of(IdType::Person, $person), Id::generate(IdType::Tombstone), 'silo', $app->siloId, [], 'za-popia-2026',
            [\SiloKit\Contracts\Communications\Recipient::of('sms', '+27821234533'), \SiloKit\Contracts\Communications\Recipient::of('whatsapp', '+27821234533')]);
        $report = self::work()->run($app, static fn ($tx) => $eraser->erase($tx, $subject))->toContract($subject);
        self::assertSame([['kind' => 'message', 'erased' => 3, 'de_identified' => 1, 'retained' => 0]], $report['records'], 'three open (one by a recorded fingerprint, one by a given address), one sent');
        $row = fn (array $m): array => self::$admin->query("SELECT status, recipient_masked, recipient_fingerprint, sealed IS NULL AS unsealed
            FROM communication_messages WHERE message_id = '{$m['message_id']}'")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['sent', 'erased', 'erased', true], array_values($row($delivered)));
        self::assertSame(['dropped', 'erased', 'erased', true], array_values($row($byAddress)), 'found by the fingerprint a message to the PERSON recorded');
        self::assertSame(['dropped', 'erased', 'erased', true], array_values($row($queued)));
        self::assertSame(['dropped', 'erased', 'erased', true], array_values($row($oldPhone)), 'found by an address module-auth gave');
        self::assertSame('queued', $row($someoneElse)['status']);
        self::assertNotSame('erased', $row($someoneElse)['recipient_fingerprint']);
        self::assertSame(3, (int) self::$admin->query("SELECT count(*) FROM silokit_outbox_messages WHERE event->>'event_type' = 'MessageClosed'
            AND event->>'causation_id' = '{$subject->tombstoneId->value}'")->fetchColumn());
        self::assertSame([['kind' => 'message', 'erased' => 0, 'de_identified' => 0, 'retained' => 0]], self::work()->run($app, static fn ($tx) => $eraser->erase($tx, $subject))->toContract($subject)['records'], 'safe to repeat');
    }

    public function testWhatsAppRoundTripsWithItsConnectionAndALateFailureIsKeptOnce(): void
    {
        $app = Contexts::service('SILO-COMMS-W');
        $probe = new Work(new InMemoryMessageRecords());
        $conversations = new FakeConversations(Id::generate(IdType::Connection), $probe);
        $conversations->lastInbound['+27821234589'] = '2026-12-04T09:30:00Z';
        $meta = new ScriptedWhatsApp('meta', $probe);
        $queue = new MessageQueue(self::work(), new Authorizer(), self::$clock, new PgMessageRecords(), new Sealer(['k1' => str_repeat('s', 32)], 'k1'),
            str_repeat('f', 32), [$this->sms], [$meta], static fn () => $conversations);
        $request = ['channel' => 'whatsapp', 'category' => 'operational', 'purpose' => 'order_ready', 'recipient' => '+27821234589',
            'content' => ['type' => 'buttons', 'body' => 'Collect order 1042?', 'buttons' => [['id' => 'yes', 'title' => 'Yes'], ['id' => 'no', 'title' => 'No']]],
            'subject_ref' => null, 'expires_at' => null, 'connection_id' => $conversations->connectionId->value];
        $key = self::key();
        $m = $queue->send($app, $request, $key);
        self::assertSame(CanonicalJson::encode($m), CanonicalJson::encode($queue->send($app, $request, $key)));
        self::assertSame($conversations->connectionId->value, self::$admin->query("SELECT connection_id FROM communication_messages WHERE message_id = '{$m['message_id']}'")->fetchColumn());

        self::assertSame(1, $queue->deliverDue($app));
        self::assertSame(['type' => 'buttons', 'body' => 'Collect order 1042?', 'buttons' => [['id' => 'yes', 'title' => 'Yes'], ['id' => 'no', 'title' => 'No']]],
            $meta->sent[0][0]->content, 'opened after the round trip');
        $queue->recordDeliveryFailure($app, 'meta', 'wamid.meta.1', '131026', '2026-12-04T10:00:07Z');
        $queue->recordDeliveryFailure($app, 'meta', 'wamid.meta.1', '131047', '2026-12-04T10:00:09Z');
        $read = $queue->message($app, Id::of(IdType::Message, $m['message_id']));
        self::assertSame(['sent', 'native', ['code' => '131026', 'failed_at' => '2026-12-04T10:00:07Z']], [$read['status'], $read['rendered_as'], $read['delivery_error']]);
        $queue->recordDeliveryFailure(Contexts::service('SILO-COMMS-X'), 'meta', 'wamid.meta.1', '1', '2026-12-04T10:00:09Z'); // another Silo finds nothing
        self::assertSame('131026', self::$admin->query("SELECT delivery_error_code FROM communication_messages WHERE message_id = '{$m['message_id']}'")->fetchColumn());

        $id = $m['message_id'];
        foreach (["UPDATE communication_messages SET connection_id = '" . Id::generate(IdType::Connection)->value . "' WHERE message_id = ?",
            "UPDATE communication_messages SET rendered_as = 'numbered_text' WHERE message_id = ?",
            "UPDATE communication_messages SET delivery_error_code = 'x' WHERE message_id = ?",
            "UPDATE communication_messages SET delivery_failed_at = NULL WHERE message_id = ?"] as $sql) {
            try {
                self::$admin->prepare($sql)->execute([$id]);
                self::fail("accepted: {$sql}");
            } catch (\PDOException $e) {
                self::assertSame('23514', $e->getCode(), $sql . ' ' . $e->getMessage());
            }
        }
        $sms = $this->queue->send($app, self::sms(), self::key());
        foreach (["UPDATE communication_messages SET connection_id = '" . Id::generate(IdType::Connection)->value . "' WHERE message_id = ?" => '23514',
            "UPDATE communication_messages SET delivery_error_code = 'x', delivery_failed_at = now() WHERE message_id = ?" => '23514'] as $sql => $code) {
            try {
                self::$admin->prepare($sql)->execute([$sms['message_id']]);
                self::fail("accepted: {$sql}");
            } catch (\PDOException $e) {
                self::assertSame($code, $e->getCode(), $sql . ' ' . $e->getMessage());
            }
        }
        try {
            self::$admin->exec("INSERT INTO communication_messages (silo_id, message_id, channel, category, purpose, recipient_masked, recipient_fingerprint, key_id, sealed)
                VALUES ('SILO-COMMS-W', '" . Id::generate(IdType::Message)->value . "', 'fax', 'operational', 'order_ready', 'erased', 'erased', 'k1', '\\x00')");
            self::fail('an unknown channel');
        } catch (\PDOException $e) {
            self::assertSame('23503', $e->getCode(), 'channels are a lookup table (D61)');
        }
        self::assertSame(['email', 'sms', 'whatsapp'], self::$admin->query('SELECT channel FROM communication_channels ORDER BY channel')->fetchAll(\PDO::FETCH_COLUMN));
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
