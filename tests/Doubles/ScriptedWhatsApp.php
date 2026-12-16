<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Doubles;

use SiloKit\Contracts\Channels\WhatsAppConnection;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Communications\WhatsAppSent;
use SiloKit\Contracts\Communications\WhatsAppTransport;

/** A WhatsApp provider that does what the test says. */
final class ScriptedWhatsApp implements WhatsAppTransport
{
    /** @var list<array{0: OutboundMessage, 1: WhatsAppConnection}> */
    public array $sent = [];
    public ?TransportFailure $fail = null;
    public bool $calledInsideWork = false;

    public function __construct(private readonly string $provider, private readonly Work $work, private readonly string $renderedAs = 'native')
    {
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function send(OutboundMessage $message, WhatsAppConnection $connection): WhatsAppSent
    {
        $this->calledInsideWork = $this->calledInsideWork || $this->work->open;
        if ($this->fail !== null) {
            $f = $this->fail;
            $this->fail = null;

            throw $f;
        }
        $this->sent[] = [$message, $connection];

        return new WhatsAppSent("wamid.{$this->provider}." . \count($this->sent), $message->content['type'] === 'text' ? 'native' : $this->renderedAs);
    }
}
