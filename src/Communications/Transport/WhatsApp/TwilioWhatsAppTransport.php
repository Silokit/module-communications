<?php

declare(strict_types=1);

namespace SiloKit\Communications\Transport\WhatsApp;

use SiloKit\Contracts\Channels\WhatsAppConnection;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Communications\WhatsAppRules;
use SiloKit\Contracts\Communications\WhatsAppSent;
use SiloKit\Contracts\Communications\WhatsAppTransport;

/**
 * WhatsApp through Twilio's Messages API (D60 W6), for the sandbox and for numbers Twilio hosts. Text goes as
 * Body; buttons and lists go as numbered text (rule communications.whatsapp-fallback, rendered_as
 * numbered_text); a template goes by its content SID (provider_template_ref, HX…) with numbered variables.
 *
 * Retried: no answer, HTTP 429 and 5xx, refused credentials (they can be fixed). Anything else Twilio refuses
 * (an invalid number, a body too long) is permanent, with Twilio's code.
 */
final class TwilioWhatsAppTransport implements WhatsAppTransport
{
    public function __construct(private readonly WhatsAppHttp $http, private readonly string $apiHost = 'https://api.twilio.com')
    {
    }

    public function provider(): string
    {
        return 'twilio';
    }

    public function send(OutboundMessage $message, WhatsAppConnection $connection): WhatsAppSent
    {
        if ($connection->provider !== 'twilio' || $message->recipient->channel !== 'whatsapp') {
            throw new \LogicException('A Twilio connection and a WhatsApp recipient.');
        }
        $c = $message->content;
        $form = ['From' => 'whatsapp:' . $connection->providerNumberRef, 'To' => 'whatsapp:' . $message->recipient->value()];
        $renderedAs = 'native';
        if ($c['type'] === 'template') {
            $sid = $c['provider_template_ref'] ?? null;
            if (!\is_string($sid) || $sid === '') {
                throw new TransportFailure('Twilio sends a template by its content SID; the template has none.', true);
            }
            $form['ContentSid'] = $sid;
            if ($c['parameters'] !== []) {
                $vars = [];
                foreach (array_values($c['parameters']) as $n => $p) {
                    $vars[(string) ($n + 1)] = $p;
                }
                $form['ContentVariables'] = json_encode($vars, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        } else {
            $form['Body'] = WhatsAppRules::numberedText($c);
            $renderedAs = $c['type'] === 'text' ? 'native' : 'numbered_text';
        }
        $sidAccount = $connection->secret('account_sid');
        [$status, $answer] = $this->http->post("{$this->apiHost}/2010-04-01/Accounts/" . rawurlencode($sidAccount) . '/Messages.json',
            ['Authorization' => 'Basic ' . base64_encode($sidAccount . ':' . $connection->secret('auth_token')),
                'Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query($form, '', '&', PHP_QUERY_RFC3986));
        $data = json_decode($answer, true);
        if ($status >= 200 && $status < 300) {
            $id = \is_array($data) ? ($data['sid'] ?? null) : null;
            if (!\is_string($id) || $id === '') {
                throw new TransportFailure("Twilio answered HTTP {$status} without a message SID.");
            }

            return new WhatsAppSent($id, $renderedAs);
        }
        $code = \is_array($data) && \is_int($data['code'] ?? null) ? $data['code'] : null;
        $retry = $status === 429 || $status >= 500 || $status === 401 || $status === 403 || $code === null || $code === 20429;

        throw new TransportFailure("Twilio refused the message (HTTP {$status}).", !$retry, $code === null ? null : (string) $code);
    }
}
