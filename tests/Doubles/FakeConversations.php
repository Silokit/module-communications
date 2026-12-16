<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Doubles;

use SiloKit\Contracts\Channels\Conversations;
use SiloKit\Contracts\Channels\WhatsAppConnection;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;

/**
 * module-channels as communications sees it: one connection, its templates and each recipient's last inbound
 * time. Records whether it was called inside a unit of work (it never may be: Core's do not nest).
 */
final class FakeConversations implements Conversations
{
    public string $provider = 'meta';
    public bool $paused = false;
    public bool $gone = false;
    /** @var array<string, string> E.164 => last inbound time */
    public array $lastInbound = [];
    /** @var list<array{name: string, language: string, category: string, parameter_count: int, provider_template_ref: ?string}> */
    public array $templates = [];
    public bool $calledInsideWork = false;

    public function __construct(public readonly Id $connectionId, private readonly Work $work)
    {
    }

    public function lastInboundAt(SiloContext $context, Id $connectionId, Recipient $recipient): ?string
    {
        $this->check($connectionId);

        return $this->lastInbound[$recipient->value()] ?? null;
    }

    public function templates(SiloContext $context, Id $connectionId): array
    {
        $this->check($connectionId);

        return $this->templates;
    }

    public function sendingConnection(SiloContext $context, Id $connectionId): WhatsAppConnection
    {
        $this->check($connectionId);
        if ($this->paused) {
            throw ContractViolation::validation('The connection is paused.');
        }

        return new WhatsAppConnection($connectionId, $this->provider, $this->provider === 'meta' ? '106540352242925' : '+14155238886',
            $this->provider === 'meta' ? 'v21.0' : null, 'live', ['access_token' => 'tok', 'account_sid' => 'AC1', 'auth_token' => 'tw']);
    }

    private function check(Id $connectionId): void
    {
        $this->calledInsideWork = $this->calledInsideWork || $this->work->open;
        if ($this->gone || $connectionId->value !== $this->connectionId->value) {
            throw new SiloKitException(ErrorCode::ResourceNotFound, 'No such connection in this Silo.');
        }
    }
}
