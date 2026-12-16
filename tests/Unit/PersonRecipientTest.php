<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use SiloKit\Communications\MessageQueue;
use SiloKit\Communications\Sealer;
use SiloKit\Communications\Tests\Doubles\FakeConversations;
use SiloKit\Communications\Tests\Doubles\FakePersonPhones;
use SiloKit\Communications\Tests\Doubles\ScriptedWhatsApp;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;

/** Send to a PERSON (D62, rule communications.person). */
final class PersonRecipientTest extends QueueTestCase
{
    private const PHONE = '+27821234589';
    private const NEW_PHONE = '+27831112277';

    private FakeConversations $conversations;
    private FakePersonPhones $phones;
    private ScriptedWhatsApp $meta;
    private MessageQueue $pq;
    private string $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conversations = new FakeConversations(Id::generate(IdType::Connection), $this->work);
        $this->phones = new FakePersonPhones($this->work);
        $this->person = Id::generate(IdType::Person)->value;
        $this->phones->phones[$this->person] = self::PHONE;
        $this->meta = new ScriptedWhatsApp('meta', $this->work);
        $this->pq = new MessageQueue($this->work, $this->authorizer, $this->clock, $this->records, new Sealer(['k1' => self::SEAL_SECRET], 'k1'),
            self::FINGERPRINT_KEY, [$this->email, $this->sms], [$this->meta], fn () => $this->conversations, fn () => $this->phones);
    }

    private function toPerson(string $channel = 'whatsapp', array $over = []): array
    {
        $r = ['channel' => $channel, 'category' => 'operational', 'purpose' => 'order_ready', 'recipient_person_id' => $this->person,
            'content' => $channel === 'whatsapp' ? ['type' => 'text', 'text' => 'ORD-1042 is READY.'] : ['text' => 'ORD-1042 is READY.']];

        return $over + $r + ($channel === 'whatsapp' ? ['connection_id' => $this->conversations->connectionId->value] : []);
    }

    private function refused(ErrorCode $code, callable $run): void
    {
        try {
            $run();
            self::fail("Expected {$code->value}.");
        } catch (SiloKitException $e) {
            self::assertSame($code, $e->errorCode, $e->getMessage());
        }
    }

    public function testAPersonWhoWroteToTheConnectionIsReachedAndTheirPhoneIsNeverStored(): void
    {
        $this->conversations->lastInbound[self::PHONE] = '2026-12-04T09:00:00Z';
        $m = $this->pq->send($this->app, $this->toPerson(), self::key());
        self::assertSame([$this->person, '+27*******89', 'queued'], [$m['recipient_person_id'], $m['recipient_masked'], $m['status']]);
        self::assertSame('person', $this->authorizer->requests[0]->attributes['recipient_kind']);
        self::assertStringNotContainsString(self::PHONE, serialize($this->row($m)), 'the phone is neither stored nor sealed in the clear');
        self::assertNull((new Sealer(['k1' => self::SEAL_SECRET], 'k1'))->open($this->row($m), $this->row($m)['sealed'])[0], 'the sealed part holds the PERSON');

        self::assertSame(1, $this->pq->deliverDue($this->app));
        self::assertSame(self::PHONE, $this->meta->sent[0][0]->recipient->value());
        self::assertSame('sent', $this->pq->message($this->app, Id::of(IdType::Message, $m['message_id']))['status']);
        self::assertFalse($this->phones->calledInsideWork, 'module-auth runs its own units of work; they never nest');
        self::assertFalse($this->conversations->calledInsideWork);
    }

    public function testAPersonaInTheSiloReachesThemBySmsAndAnAddressStillSaysAddress(): void
    {
        $this->phones->personas[] = $this->person;
        $m = $this->pq->send($this->app, $this->toPerson('sms'), self::key());
        self::assertSame('queued', $m['status']);
        $this->pq->deliverDue($this->app);
        self::assertSame(self::PHONE, $this->sms->sent[0]->recipient->value());

        $this->pq->send($this->app, self::sms(), self::key());
        self::assertSame('address', end($this->authorizer->requests)->attributes['recipient_kind']);
    }

    public function testOneCodeForEveryReasonAPersonCannotBeReached(): void
    {
        // No PERSONA here and never wrote: WhatsApp and SMS alike.
        $this->refused(ErrorCode::RecipientUnavailable, fn () => $this->pq->send($this->app, $this->toPerson(), self::key()));
        $this->conversations->lastInbound[self::PHONE] = '2026-12-04T09:00:00Z';
        $this->refused(ErrorCode::RecipientUnavailable, fn () => $this->pq->send($this->app, $this->toPerson('sms'), self::key()));
        // No bound phone, though a PERSONA here.
        $this->phones->personas[] = $other = Id::generate(IdType::Person)->value;
        $this->refused(ErrorCode::RecipientUnavailable, fn () => $this->pq->send($this->app, $this->toPerson('sms', ['recipient_person_id' => $other]), self::key()));
        self::assertSame([], $this->records->rows, 'nothing queued');
        // Policy is asked first: a caller who may not send learns nothing about the PERSON.
        $this->authorizer->deny = ['SEND'];
        $before = $this->phones->lookups;
        $this->refused(ErrorCode::PolicyDenied, fn () => $this->pq->send($this->app, $this->toPerson(), self::key()));
        self::assertSame($before, $this->phones->lookups);
    }

    public function testTheShapeOfAPersonRequest(): void
    {
        $this->phones->personas[] = $this->person;
        $this->refused(ErrorCode::ValidationFailed, fn () => $this->pq->send($this->app, $this->toPerson('sms', ['recipient' => self::PHONE]), self::key()));
        $this->refused(ErrorCode::ValidationFailed, fn () => $this->pq->send($this->app, ['channel' => 'email', 'category' => 'transactional', 'purpose' => 'receipt',
            'recipient_person_id' => $this->person, 'content' => ['subject' => 'Receipt', 'text' => 'Thanks']], self::key()));
        $this->refused(ErrorCode::ValidationFailed, fn () => $this->pq->send($this->app, $this->toPerson('sms', ['recipient_person_id' => Id::generate(IdType::Persona)->value]), self::key()));
        $noAuth = new MessageQueue($this->work, $this->authorizer, $this->clock, $this->records, new Sealer(['k1' => self::SEAL_SECRET], 'k1'),
            self::FINGERPRINT_KEY, [$this->sms]);
        $this->refused(ErrorCode::ValidationFailed, fn () => $noAuth->send($this->app, $this->toPerson('sms'), self::key()));
    }

    public function testAReplayAnswersTheSameWithoutAskingAgain(): void
    {
        $this->phones->personas[] = $this->person;
        $key = self::key();
        $m = $this->pq->send($this->app, $this->toPerson('sms'), $key);
        $lookups = $this->phones->lookups;
        self::assertSame($m, $this->pq->send($this->app, $this->toPerson('sms'), $key));
        self::assertSame($lookups, $this->phones->lookups);
        $this->refused(ErrorCode::IdempotencyConflict, fn () => $this->pq->send($this->app, $this->toPerson('sms', ['recipient_person_id' => Id::generate(IdType::Person)->value]), $key));
    }

    public function testDeliveryUsesThePhoneNowAndGivesUpWhenThereIsNone(): void
    {
        $this->phones->personas[] = $this->person;
        $moved = $this->pq->send($this->app, $this->toPerson('sms'), self::key());
        $this->phones->phones[$this->person] = self::NEW_PHONE; // recovered to a new number while queued
        $this->pq->deliverDue($this->app);
        self::assertSame(self::NEW_PHONE, $this->sms->sent[0]->recipient->value(), 'never the old number');
        self::assertSame('sent', $this->pq->message($this->app, Id::of(IdType::Message, $moved['message_id']))['status']);

        $gone = $this->pq->send($this->app, $this->toPerson('sms'), self::key());
        unset($this->phones->phones[$this->person]);
        $this->pq->deliverDue($this->app);
        $closed = $this->pq->message($this->app, Id::of(IdType::Message, $gone['message_id']));
        self::assertSame('given_up', $closed['status']);
        self::assertNull($this->row($closed)['sealed']);
        self::assertCount(1, $this->sms->sent);
        self::assertContains('GIVE_UP', $this->auditActions());
    }

    public function testAWhatsAppWindowThatClosedIsStillWindowClosed(): void
    {
        $this->conversations->lastInbound[self::PHONE] = '2026-12-03T09:00:00Z'; // wrote, but over 24 hours ago
        $this->refused(ErrorCode::WhatsAppWindowClosed, fn () => $this->pq->send($this->app, $this->toPerson(), self::key()));
    }

    public function testARecordWhosePersonWasChangedDoesNotOpen(): void
    {
        $this->phones->personas[] = $this->person;
        $m = $this->pq->send($this->app, $this->toPerson('sms'), self::key());
        $row = $this->row($m);
        $sealer = new Sealer(['k1' => self::SEAL_SECRET], 'k1');
        self::assertNotNull($sealer->open($row, $row['sealed']));
        self::assertNull($sealer->open(['recipient_person_id' => Id::generate(IdType::Person)->value] + $row, $row['sealed']));
        self::assertNull($sealer->open(['recipient_person_id' => null] + $row, $row['sealed']));
    }
}
