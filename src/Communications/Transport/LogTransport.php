<?php

declare(strict_types=1);

namespace SiloKit\Communications\Transport;

use SiloKit\Contracts\Communications\MessageTransport;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\TransportFailure;

/**
 * Development only: appends each message to a file instead of sending it, so a developer can read a
 * sign-in code without a provider. It writes the masked recipient, never the real one, but it does
 * write the content: CommunicationsModule refuses it outside development.
 */
final class LogTransport implements MessageTransport
{
    public function __construct(private readonly string $channel, private readonly string $path)
    {
        if (!\in_array($channel, ['email', 'sms'], true) || $path === '') {
            throw new \InvalidArgumentException('A log transport has a channel (email or sms) and a file.');
        }
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function provider(): string
    {
        return 'log';
    }

    public function send(OutboundMessage $message): ?string
    {
        $line = json_encode(['message_id' => $message->messageId->value, 'channel' => $this->channel, 'to' => $message->recipient->masked(),
            'purpose' => $message->purpose, 'content' => $message->content], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (@file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new TransportFailure('The development log could not be written.');
        }

        return 'log-' . $message->messageId->value;
    }
}
