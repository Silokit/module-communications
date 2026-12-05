<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Communications\MessageQueue;
use SiloKit\Communications\Sealer;
use SiloKit\Communications\Tests\Doubles\Authorizer;
use SiloKit\Communications\Tests\Doubles\Clock;
use SiloKit\Communications\Tests\Doubles\Contexts;
use SiloKit\Communications\Tests\Doubles\InMemoryMessageRecords;
use SiloKit\Communications\Tests\Doubles\ScriptedTransport;
use SiloKit\Communications\Tests\Doubles\Work;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

abstract class QueueTestCase extends TestCase
{
    protected const SEAL_SECRET = 'seal-secret-0123456789abcdefghijklmnop';
    protected const FINGERPRINT_KEY = 'fingerprint-key-0123456789abcdefghijkl';

    protected InMemoryMessageRecords $records;
    protected Work $work;
    protected Authorizer $authorizer;
    protected Clock $clock;
    protected ScriptedTransport $email;
    protected ScriptedTransport $sms;
    protected MessageQueue $queue;
    protected SiloContext $app;

    protected function setUp(): void
    {
        $this->records = new InMemoryMessageRecords();
        $this->work = new Work($this->records);
        $this->authorizer = new Authorizer();
        $this->clock = new Clock('2026-12-04T10:00:00Z');
        $this->email = new ScriptedTransport('email', $this->work);
        $this->sms = new ScriptedTransport('sms', $this->work);
        $this->queue = $this->queue([$this->email, $this->sms]);
        $this->app = Contexts::service('SILO-MAIL');
    }

    /** @param list<\SiloKit\Contracts\Communications\MessageTransport> $transports */
    protected function queue(array $transports, ?Sealer $sealer = null): MessageQueue
    {
        return new MessageQueue($this->work, $this->authorizer, $this->clock, $this->records,
            $sealer ?? new Sealer(['k1' => self::SEAL_SECRET], 'k1'), self::FINGERPRINT_KEY, $transports);
    }

    /** @return array<string, mixed> */
    protected static function email(array $over = []): array
    {
        return $over + ['channel' => 'email', 'category' => 'transactional', 'purpose' => 'sign_in_code', 'recipient' => 'Thandi@Example.co.za',
            'content' => ['subject' => 'Your code', 'text' => 'Your code is 482913.', 'html' => null], 'subject_ref' => null, 'expires_at' => null];
    }

    /** @return array<string, mixed> */
    protected static function sms(array $over = []): array
    {
        return $over + ['channel' => 'sms', 'category' => 'operational', 'purpose' => 'order_ready', 'recipient' => '+27821234589',
            'content' => ['text' => 'Order 1042 is ready.'], 'subject_ref' => ['ref_type' => 'order', 'ref_id' => '1042'], 'expires_at' => null];
    }

    protected static function key(string $suffix = ''): IdempotencyKey
    {
        return IdempotencyKey::of('comms-test-key-' . ($suffix === '' ? bin2hex(random_bytes(6)) : $suffix));
    }

    /** @return list<string> */
    protected function auditActions(): array
    {
        return array_column($this->work->audit, 'action');
    }

    protected function row(array $message): array
    {
        return $this->records->rows[$message['message_id']];
    }
}
