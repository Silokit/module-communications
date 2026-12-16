<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Communications\Transport\WhatsApp\MetaWhatsAppTransport;
use SiloKit\Communications\Transport\WhatsApp\TwilioWhatsAppTransport;
use SiloKit\Communications\Tests\Doubles\FakeHttp;
use SiloKit\Contracts\Channels\WhatsAppConnection;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;

/** The Meta Cloud API and Twilio adapters (D60 W6): what they post, and which refusals are permanent. */
final class WhatsAppTransportsTest extends TestCase
{
    private FakeHttp $http;

    protected function setUp(): void
    {
        $this->http = new FakeHttp();
    }

    private static function message(array $content): OutboundMessage
    {
        return new OutboundMessage(Id::generate(IdType::Message), Recipient::of('whatsapp', '+27821234589'), 'order_ready', $content, Id::generate(IdType::Connection));
    }

    private static function meta(): WhatsAppConnection
    {
        return new WhatsAppConnection(Id::generate(IdType::Connection), 'meta', '106540352242925', 'v21.0', 'live', ['access_token' => 'EAAtoken']);
    }

    private static function twilio(): WhatsAppConnection
    {
        return new WhatsAppConnection(Id::generate(IdType::Connection), 'twilio', '+14155238886', null, 'test', ['account_sid' => 'AC123', 'auth_token' => 'secret']);
    }

    /** @return array<string, mixed> */
    private function lastJson(): array
    {
        return json_decode(end($this->http->requests)['body'], true);
    }

    public function testMetaPostsEachContentTypeNatively(): void
    {
        $t = new MetaWhatsAppTransport($this->http);
        $this->http->answers = array_fill(0, 4, [200, '{"messaging_product":"whatsapp","messages":[{"id":"wamid.HBgM"}]}']);

        $sent = $t->send(self::message(['type' => 'text', 'text' => 'Hi']), self::meta());
        self::assertSame(['wamid.HBgM', 'native'], [$sent->providerMessageId, $sent->renderedAs]);
        $r = $this->http->requests[0];
        self::assertSame('https://graph.facebook.com/v21.0/106540352242925/messages', $r['url']);
        self::assertSame('Bearer EAAtoken', $r['headers']['Authorization']);
        self::assertSame(['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => '27821234589', 'type' => 'text',
            'text' => ['preview_url' => false, 'body' => 'Hi']], $this->lastJson());

        $t->send(self::message(['type' => 'buttons', 'body' => 'Pay now?', 'buttons' => [['id' => 'pay', 'title' => 'Pay'], ['id' => 'later', 'title' => 'Later']]]), self::meta());
        self::assertSame(['type' => 'button', 'body' => ['text' => 'Pay now?'], 'action' => ['buttons' => [
            ['type' => 'reply', 'reply' => ['id' => 'pay', 'title' => 'Pay']], ['type' => 'reply', 'reply' => ['id' => 'later', 'title' => 'Later']]]]],
            $this->lastJson()['interactive']);

        $t->send(self::message(['type' => 'list', 'body' => 'Choose', 'button_label' => 'Ranks', 'rows' => [['id' => 'r1', 'title' => 'Bree', 'description' => 'Taxi rank'], ['id' => 'r2', 'title' => 'Noord']]]), self::meta());
        self::assertSame(['button' => 'Ranks', 'sections' => [['rows' => [['id' => 'r1', 'title' => 'Bree', 'description' => 'Taxi rank'], ['id' => 'r2', 'title' => 'Noord']]]]],
            $this->lastJson()['interactive']['action']);

        $t->send(self::message(['type' => 'template', 'name' => 'order_ready', 'language' => 'en', 'parameters' => ['1042'], 'provider_template_ref' => null]), self::meta());
        self::assertSame(['name' => 'order_ready', 'language' => ['code' => 'en'], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '1042']]]]],
            $this->lastJson()['template']);
    }

    public function testMetaRefusalsArePermanentUnlessMetaSaysToWait(): void
    {
        $t = new MetaWhatsAppTransport($this->http);
        $cases = [
            [[400, '{"error":{"code":131026,"message":"Message undeliverable"}}'], true, '131026'],
            [[400, '{"error":{"code":132001,"message":"Template name does not exist"}}'], true, '132001'],
            [[400, '{"error":{"code":130429,"message":"Rate limit hit"}}'], false, '130429'],
            [[429, '{"error":{"code":4}}'], false, '4'],
            [[401, '{"error":{"code":190,"message":"token expired"}}'], false, '190'],
            [[502, '<html>Bad gateway</html>'], false, null],
            [[200, '{}'], false, null],
        ];
        foreach ($cases as [$answer, $permanent, $code]) {
            $this->http->answers = [$answer];
            try {
                $t->send(self::message(['type' => 'text', 'text' => 'Hi']), self::meta());
                self::fail('Refused: ' . $answer[1]);
            } catch (TransportFailure $e) {
                self::assertSame([$permanent, $code], [$e->permanent, $e->providerCode], $answer[1]);
                self::assertStringNotContainsString('821234589', $e->getMessage());
                self::assertStringNotContainsString('EAAtoken', $e->getMessage());
            }
        }
    }

    public function testTwilioSendsNumberedTextAndTemplatesByContentSid(): void
    {
        $t = new TwilioWhatsAppTransport($this->http);
        $this->http->answers = array_fill(0, 3, [201, '{"sid":"SM9a8b","status":"queued"}']);

        self::assertSame('native', $t->send(self::message(['type' => 'text', 'text' => 'Hi']), self::twilio())->renderedAs);
        $r = $this->http->requests[0];
        self::assertSame('https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json', $r['url']);
        self::assertSame('Basic ' . base64_encode('AC123:secret'), $r['headers']['Authorization']);
        parse_str($r['body'], $form);
        self::assertSame(['From' => 'whatsapp:+14155238886', 'To' => 'whatsapp:+27821234589', 'Body' => 'Hi'], $form);

        $sent = $t->send(self::message(['type' => 'buttons', 'body' => 'Pay now?', 'buttons' => [['id' => 'pay', 'title' => 'Pay'], ['id' => 'later', 'title' => 'Later']]]), self::twilio());
        self::assertSame(['SM9a8b', 'numbered_text'], [$sent->providerMessageId, $sent->renderedAs]);
        parse_str($this->http->requests[1]['body'], $form);
        self::assertSame("Pay now?\n\n1. Pay\n2. Later", $form['Body']);

        $t->send(self::message(['type' => 'template', 'name' => 'order_ready', 'language' => 'en', 'parameters' => ['1042', 'Bree'], 'provider_template_ref' => 'HX5e1']), self::twilio());
        parse_str($this->http->requests[2]['body'], $form);
        self::assertSame(['HX5e1', '{"1":"1042","2":"Bree"}'], [$form['ContentSid'], $form['ContentVariables']]);
        self::assertArrayNotHasKey('Body', $form);
    }

    public function testTwilioRefusals(): void
    {
        $t = new TwilioWhatsAppTransport($this->http);
        foreach ([[[400, '{"code":21211,"message":"Invalid To"}'], true, '21211'], [[429, '{"code":20429}'], false, '20429'],
            [[503, ''], false, null], [[401, '{"code":20003}'], false, '20003']] as [$answer, $permanent, $code]) {
            $this->http->answers = [$answer];
            try {
                $t->send(self::message(['type' => 'text', 'text' => 'Hi']), self::twilio());
                self::fail('Refused.');
            } catch (TransportFailure $e) {
                self::assertSame([$permanent, $code], [$e->permanent, $e->providerCode]);
            }
        }
        try {
            $t->send(self::message(['type' => 'template', 'name' => 'x', 'language' => 'en', 'parameters' => [], 'provider_template_ref' => null]), self::twilio());
            self::fail('No content SID.');
        } catch (TransportFailure $e) {
            self::assertTrue($e->permanent);
        }
    }
}
