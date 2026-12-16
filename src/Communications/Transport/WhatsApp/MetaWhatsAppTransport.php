<?php

declare(strict_types=1);

namespace SiloKit\Communications\Transport\WhatsApp;

use SiloKit\Contracts\Channels\WhatsAppConnection;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Communications\WhatsAppSent;
use SiloKit\Contracts\Communications\WhatsAppTransport;

/**
 * WhatsApp through Meta's Cloud API (D60 W6): POST /{version}/{phone number id}/messages with the connection's
 * access token. Text, reply buttons, lists and templates all go native.
 *
 * Retried: no answer, HTTP 429 and 5xx, an expired or refused token (it can be fixed), and Meta's throttling and
 * temporary codes. Anything else Meta refuses is permanent: the worker gives the message up with Meta's code.
 */
final class MetaWhatsAppTransport implements WhatsAppTransport
{
    /** Meta error codes that say "try again later" (throttling, temporary, unknown). */
    private const RETRY_CODES = [1, 2, 4, 17, 190, 80007, 130429, 131000, 131016, 131048, 131056, 133016];

    public function __construct(private readonly WhatsAppHttp $http, private readonly string $graphHost = 'https://graph.facebook.com')
    {
    }

    public function provider(): string
    {
        return 'meta';
    }

    public function send(OutboundMessage $message, WhatsAppConnection $connection): WhatsAppSent
    {
        if ($connection->provider !== 'meta' || $message->recipient->channel !== 'whatsapp') {
            throw new \LogicException('A Meta connection and a WhatsApp recipient.');
        }
        $version = $connection->graphApiVersion ?? throw new TransportFailure('The Meta connection has no Graph API version.', true);
        $body = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => ltrim($message->recipient->value(), '+')]
            + self::payload($message->content);
        [$status, $answer] = $this->http->post("{$this->graphHost}/{$version}/" . rawurlencode($connection->providerNumberRef) . '/messages',
            ['Authorization' => 'Bearer ' . $connection->secret('access_token'), 'Content-Type' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $data = json_decode($answer, true);
        if ($status >= 200 && $status < 300) {
            $id = \is_array($data) ? ($data['messages'][0]['id'] ?? null) : null;
            if (!\is_string($id) || $id === '') {
                throw new TransportFailure("Meta answered HTTP {$status} without a message id.");
            }

            return new WhatsAppSent($id, 'native');
        }
        $code = \is_array($data) && \is_int($data['error']['code'] ?? null) ? $data['error']['code'] : null;
        $retry = $status === 429 || $status >= 500 || $status === 401 || $status === 403 || $code === null || \in_array($code, self::RETRY_CODES, true);

        throw new TransportFailure("Meta refused the message (HTTP {$status}).", !$retry, $code === null ? null : (string) $code);
    }

    /** @param array<string, mixed> $c contracts whatsapp-content @return array<string, mixed> */
    private static function payload(#[\SensitiveParameter] array $c): array
    {
        return match ($c['type']) {
            'text' => ['type' => 'text', 'text' => ['preview_url' => false, 'body' => $c['text']]],
            'buttons' => ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => $c['body']],
                'action' => ['buttons' => array_map(static fn (array $b): array => ['type' => 'reply', 'reply' => ['id' => $b['id'], 'title' => $b['title']]], $c['buttons'])]]],
            'list' => ['type' => 'interactive', 'interactive' => ['type' => 'list', 'body' => ['text' => $c['body']],
                'action' => ['button' => $c['button_label'], 'sections' => [['rows' => array_map(static fn (array $r): array
                    => ['id' => $r['id'], 'title' => $r['title']] + (isset($r['description']) ? ['description' => $r['description']] : []), $c['rows'])]]]]],
            'template' => ['type' => 'template', 'template' => ['name' => $c['name'], 'language' => ['code' => $c['language']]]
                + ($c['parameters'] === [] ? [] : ['components' => [['type' => 'body',
                    'parameters' => array_map(static fn (string $p): array => ['type' => 'text', 'text' => $p], $c['parameters'])]]])],
            default => throw new \LogicException('Unknown WhatsApp content.'),
        };
    }
}
