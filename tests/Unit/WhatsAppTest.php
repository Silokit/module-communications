<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use SiloKit\Communications\MessageQueue;
use SiloKit\Communications\Sealer;
use SiloKit\Communications\Tests\Doubles\FakeConversations;
use SiloKit\Communications\Tests\Doubles\ScriptedWhatsApp;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;

/** WhatsApp out (D60 W6–W8): rules communications.whatsapp-window, -template, -content, -fallback, -failure. */
final class WhatsAppTest extends QueueTestCase
{
    private const PHONE = '+27821234589';

    private FakeConversations $conversations;
    private ScriptedWhatsApp $meta;
    private ScriptedWhatsApp $twilio;
    private MessageQueue $wa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conversations = new FakeConversations(Id::generate(IdType::Connection), $this->work);
        $this->conversations->lastInbound[self::PHONE] = '2026-12-04T09:00:00Z';
        $this->conversations->templates = [['name' => 'order_ready', 'language' => 'en', 'category' => 'utility', 'parameter_count' => 1, 'provider_template_ref' => 'HX123']];
        $this->meta = new ScriptedWhatsApp('meta', $this->work);
        $this->twilio = new ScriptedWhatsApp('twilio', $this->work, 'numbered_text');
        $this->wa = new MessageQueue($this->work, $this->authorizer, $this->clock, $this->records, new Sealer(['k1' => self::SEAL_SECRET], 'k1'),
            self::FINGERPRINT_KEY, [$this->email], [$this->meta, $this->twilio], fn () => $this->conversations);
    }

    private function whatsapp(array $content = ['type' => 'text', 'text' => 'Your order is ready.'], array $over = []): array
    {
        return $over + ['channel' => 'whatsapp', 'category' => 'operational', 'purpose' => 'order_ready', 'recipient' => self::PHONE,
            'content' => $content, 'subject_ref' => null, 'expires_at' => null, 'connection_id' => $this->conversations->connectionId->value];
    }

    public function testATextInsideTheWindowIsQueuedSealedAndSentNativelyOnTheConnection(): void
    {
        $m = $this->wa->send($this->app, $this->whatsapp(), self::key());
        self::assertSame(['whatsapp', 'queued', $this->conversations->connectionId->value, null, null],
            [$m['channel'], $m['status'], $m['connection_id'], $m['rendered_as'], $m['delivery_error']]);
        self::assertSame('+27*******89', $m['recipient_masked']);
        self::assertStringNotContainsString('order is ready', (string) $this->row($m)['sealed']);
        self::assertSame('SEND', $this->authorizer->requests[0]->action);

        self::assertSame(1, $this->wa->deliverDue($this->app));
        [$out, $connection] = $this->meta->sent[0];
        self::assertSame(self::PHONE, $out->recipient->value());
        self::assertSame(['type' => 'text', 'text' => 'Your order is ready.'], $out->content);
        self::assertSame($this->conversations->connectionId->value, $out->connectionId?->value);
        self::assertSame('meta', $connection->provider);
        $sent = $this->wa->message($this->app, Id::of(IdType::Message, $m['message_id']));
        self::assertSame(['sent', 'meta', 'wamid.meta.1', 'native'], [$sent['status'], $sent['provider'], $sent['provider_message_id'], $sent['rendered_as']]);
        self::assertFalse($this->conversations->calledInsideWork, 'module-channels runs its own units of work; they never nest');
        self::assertFalse($this->meta->calledInsideWork);
        self::assertSame(['MessageSent'], $this->work->eventTypes());
    }

    public function testOutsideTheWindowOnlyARegisteredTemplateIsAccepted(): void
    {
        $this->clock->set('2026-12-05T09:00:00Z'); // exactly 24 hours after the last inbound message
        try {
            $this->wa->send($this->app, $this->whatsapp(), self::key());
            self::fail('The window is closed.');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::WhatsAppWindowClosed, $e->errorCode);
        }
        self::assertSame([], $this->records->rows, 'nothing queued');
        self::assertSame('SEND', $this->authorizer->requests[0]->action, 'only an allowed caller learns whether the window is open');

        $t = $this->wa->send($this->app, $this->whatsapp(['type' => 'template', 'name' => 'order_ready', 'language' => 'en', 'parameters' => ['1042']]), self::key());
        self::assertSame('queued', $t['status']);
        foreach ([['parameters' => []], ['name' => 'promo_blast'], ['language' => 'pt_BR']] as $bad) {
            try {
                $this->wa->send($this->app, $this->whatsapp($bad + ['type' => 'template', 'name' => 'order_ready', 'language' => 'en', 'parameters' => ['1042']]), self::key());
                self::fail('An unregistered template or the wrong parameters.');
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
            }
        }
    }

    public function testRequestsAreCheckedAgainstTheContentSchema(): void
    {
        $bad = [
            $this->whatsapp(over: ['connection_id' => null]),
            self::email(['connection_id' => $this->conversations->connectionId->value]),
            $this->whatsapp(['type' => 'buttons', 'body' => 'Pick', 'buttons' => [['id' => 'a', 'title' => 'A'], ['id' => 'b', 'title' => 'B'], ['id' => 'c', 'title' => 'C'], ['id' => 'd', 'title' => 'D']]]),
            $this->whatsapp(['type' => 'buttons', 'body' => 'Pick', 'buttons' => [['id' => 'a', 'title' => 'A'], ['id' => 'a', 'title' => 'Again']]]),
            $this->whatsapp(['type' => 'list', 'body' => 'Pick', 'rows' => [['id' => 'a', 'title' => 'A']]]),
            $this->whatsapp(['type' => 'text', 'text' => str_repeat('x', 4097)]),
            $this->whatsapp(['type' => 'image', 'url' => 'https://example.com/a.png']),
            $this->whatsapp(over: ['recipient' => '0821234589']),
        ];
        foreach ($bad as $n => $request) {
            try {
                $this->wa->send($this->app, $request, self::key());
                self::fail("Request {$n} is refused.");
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::ValidationFailed, $e->errorCode, "request {$n}");
            }
        }
        $this->conversations->paused = true;
        try {
            $this->wa->send($this->app, $this->whatsapp(), self::key());
            self::fail('A paused connection takes no new messages.');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
        }
    }

    public function testAReplayAnswersTheSameMessageEvenAfterTheWindowCloses(): void
    {
        $key = self::key();
        $m = $this->wa->send($this->app, $this->whatsapp(), $key);
        $this->clock->set('2026-12-06T09:00:00Z');
        self::assertSame($m, $this->wa->send($this->app, $this->whatsapp(), $key));
        self::assertCount(1, $this->records->rows);
    }

    public function testAWindowThatClosesWhileQueuedGivesTheMessageUpWithoutCallingTheProvider(): void
    {
        $m = $this->wa->send($this->app, $this->whatsapp(), self::key());
        $this->clock->set('2026-12-05T09:00:01Z');
        self::assertSame(1, $this->wa->deliverDue($this->app));
        self::assertSame([], $this->meta->sent);
        $row = $this->row($m);
        self::assertSame(['given_up', null], [$row['status'], $row['sealed']]);
        self::assertSame(['SEND', 'GIVE_UP'], $this->auditActions());
        self::assertStringStartsWith('window_closed', (string) $this->work->audit[1]['reason']);
    }

    public function testPermanentFailuresGiveUpAtOnceAndOthersRetry(): void
    {
        $retry = $this->wa->send($this->app, $this->whatsapp(), self::key());
        $this->meta->fail = new TransportFailure('Meta refused the message (HTTP 503).');
        $this->wa->deliverDue($this->app);
        self::assertSame('retrying', $this->row($retry)['status']);

        $permanent = $this->wa->send($this->app, $this->whatsapp(['type' => 'text', 'text' => 'Again']), self::key());
        $this->meta->fail = new TransportFailure('Meta refused the message (HTTP 400).', true, '131026');
        $this->wa->deliverDue($this->app);
        $row = $this->row($permanent);
        self::assertSame(['given_up', 1], [$row['status'], $row['attempts']]);
        self::assertSame('Meta refused the message (HTTP 400). (provider code 131026)', end($this->work->audit)['reason']);
    }

    public function testAPausedConnectionRetriesAndAGoneOneGivesUp(): void
    {
        $paused = $this->wa->send($this->app, $this->whatsapp(), self::key());
        $this->conversations->paused = true;
        $this->wa->deliverDue($this->app);
        self::assertSame('retrying', $this->row($paused)['status']);

        $this->conversations->paused = false;
        $gone = $this->wa->send($this->app, $this->whatsapp(['type' => 'text', 'text' => 'Again']), self::key());
        $this->conversations->gone = true;
        $this->wa->deliverDue($this->app);
        self::assertSame('given_up', $this->row($gone)['status']);
    }

    public function testTwilioRecordsNumberedTextAndGetsTheTemplatesContentSid(): void
    {
        $this->conversations->provider = 'twilio';
        $list = $this->wa->send($this->app, $this->whatsapp(['type' => 'list', 'body' => 'Choose a rank', 'button_label' => 'Ranks',
            'rows' => [['id' => 'rank:jhb', 'title' => 'Park Station'], ['id' => 'rank:bree', 'title' => 'Bree', 'description' => 'Taxi rank']]]), self::key());
        $template = $this->wa->send($this->app, $this->whatsapp(['type' => 'template', 'name' => 'order_ready', 'language' => 'en', 'parameters' => ['1042']]), self::key());
        self::assertSame(2, $this->wa->deliverDue($this->app));
        self::assertSame(['sent', 'twilio', 'numbered_text'], [$this->row($list)['status'], $this->row($list)['provider'], $this->row($list)['rendered_as']]);
        $sentTemplate = array_values(array_filter($this->twilio->sent, static fn (array $s): bool => $s[0]->content['type'] === 'template'))[0][0];
        self::assertSame('HX123', $sentTemplate->content['provider_template_ref']);
        self::assertSame([], $this->meta->sent);
        self::assertSame('sent', $this->row($template)['status']);
    }

    public function testALateFailureIsRecordedOnceAndTheMessageStaysSent(): void
    {
        $m = $this->wa->send($this->app, $this->whatsapp(), self::key());
        $this->wa->deliverDue($this->app);
        $this->wa->recordDeliveryFailure($this->app, 'meta', 'wamid.meta.1', '131047', '2026-12-04T10:00:05Z');
        $this->wa->recordDeliveryFailure($this->app, 'meta', 'wamid.meta.1', '131026', '2026-12-04T10:00:09Z');
        $this->wa->recordDeliveryFailure($this->app, 'meta', 'wamid.unknown', '131026', '2026-12-04T10:00:09Z');
        $this->wa->recordDeliveryFailure($this->app, 'twilio', 'wamid.meta.1', '63016', '2026-12-04T10:00:09Z');
        $read = $this->wa->message($this->app, Id::of(IdType::Message, $m['message_id']));
        self::assertSame(['sent', ['code' => '131047', 'failed_at' => '2026-12-04T10:00:05Z']], [$read['status'], $read['delivery_error']]);
        self::assertSame(['SEND', 'DELIVERY_FAILED'], $this->auditActions());

        try {
            $this->wa->recordDeliveryFailure($this->app, 'meta', 'wamid.meta.1', 'no spaces allowed', '2026-12-04T10:00:09Z');
            self::fail('A provider code has no spaces.');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
        }
    }

    public function testWithoutModuleChannelsWhatsAppIsRefused(): void
    {
        try {
            $this->queue->send($this->app, $this->whatsapp(), self::key());
            self::fail('No module-channels.');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
        }
        $sms = $this->queue->send($this->app, self::sms(), self::key());
        self::assertSame(['queued', null], [$sms['status'], $sms['connection_id']], 'email and SMS are unchanged');
    }
}
