<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Doubles;

use SiloKit\Contracts\Communications\MessageTransport;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\TransportFailure;

/**
 * A provider that does what the test says: sends, or fails the next N sends. Records each message it
 * was given and whether a unit of work was open at the time (it never should be).
 */
final class ScriptedTransport implements MessageTransport
{
    /** @var list<OutboundMessage> */
    public array $sent = [];
    public int $failNext = 0;
    public ?string $failText = null;
    public bool $calledInsideWork = false;

    public function __construct(private readonly string $channel, private readonly Work $work)
    {
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function provider(): string
    {
        return 'scripted';
    }

    public function send(OutboundMessage $message): ?string
    {
        $this->calledInsideWork = $this->calledInsideWork || $this->work->open;
        if ($this->failNext > 0) {
            $this->failNext--;

            throw new TransportFailure($this->failText ?? 'provider timeout');
        }
        $this->sent[] = $message;

        return 'prov-' . \count($this->sent);
    }
}
