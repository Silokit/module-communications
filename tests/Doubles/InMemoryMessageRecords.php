<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Doubles;

use SiloKit\Communications\MessageRecords;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Time\Timestamp;

/**
 * MessageRecords in memory, for unit tests only. One Silo per instance is enough here: the Silo
 * isolation of the real records is row-level security, tested in Integration.
 */
final class InMemoryMessageRecords implements MessageRecords
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];
    public ?array $settingsRow = null;
    /** @var array<string, array{request_hash: string, result: array<string, mixed>}> */
    public array $requests = [];
    /** @var list<array{0: string, 1: string}>|null when set, every status change must be one of these (from, to) */
    public ?array $transitions = null;
    /** @var list<array{0: string, 1: string}> */
    public array $moves = [];

    public function snapshot(): array
    {
        return [$this->rows, $this->settingsRow, $this->requests];
    }

    public function restore(array $s): void
    {
        [$this->rows, $this->settingsRow, $this->requests] = $s;
    }

    public function lock(WorkTransaction $tx, string $name): void
    {
    }

    public function insert(WorkTransaction $tx, array $row): void
    {
        if (isset($this->rows[$row['message_id']])) {
            throw new \LogicException('duplicate message');
        }
        $this->rows[$row['message_id']] = $row;
    }

    public function byId(WorkTransaction $tx, string $messageId): ?array
    {
        return isset($this->rows[$messageId]) ? self::shaped($this->rows[$messageId]) : null;
    }

    public function byProviderMessageId(WorkTransaction $tx, string $provider, string $providerMessageId): ?array
    {
        foreach ($this->rows as $r) {
            if ($r['provider'] === $provider && $r['provider_message_id'] === $providerMessageId) {
                return self::shaped($r);
            }
        }

        return null;
    }

    /** As PgMessageRecords reads it: the delivery error columns become one field. */
    private static function shaped(array $r): array
    {
        $r += ['connection_id' => null, 'rendered_as' => null, 'delivery_error' => null, 'recipient_person_id' => null];
        if (($r['delivery_error_code'] ?? null) !== null) {
            $r['delivery_error'] = ['code' => $r['delivery_error_code'], 'failed_at' => $r['delivery_failed_at']];
        }
        unset($r['delivery_error_code'], $r['delivery_failed_at']);

        return $r;
    }

    public function nextDue(WorkTransaction $tx, Timestamp $now, Timestamp $staleBefore): ?array
    {
        $due = array_filter($this->rows, static fn (array $r): bool => $r['status'] === 'queued'
            || ($r['status'] === 'retrying' && Timestamp::parse($r['next_attempt_at'])->value <= $now->value)
            || ($r['status'] === 'sending' && Timestamp::parse($r['claimed_at'])->value < $staleBefore->value));
        uasort($due, static fn (array $a, array $b): int => [$a['next_attempt_at'] ?? $a['created_at'], $a['message_id']] <=> [$b['next_attempt_at'] ?? $b['created_at'], $b['message_id']]);

        return $due === [] ? null : self::shaped(reset($due));
    }

    public function admitted(WorkTransaction $tx, string $fingerprint, string $channel, Timestamp $from, Timestamp $to): int
    {
        return \count(array_filter($this->rows, static fn (array $r): bool => $r['recipient_fingerprint'] === $fingerprint && $r['channel'] === $channel
            && $r['admitted_at'] !== null && Timestamp::parse($r['admitted_at'])->value >= $from->value && Timestamp::parse($r['admitted_at'])->value < $to->value));
    }

    public function update(WorkTransaction $tx, string $messageId, array $changes): void
    {
        if (!isset($this->rows[$messageId])) {
            throw new \LogicException('no such message');
        }
        if (\array_key_exists('sealed', $changes) && $changes['sealed'] !== null) {
            throw new \LogicException('A sealed part is only ever erased.');
        }
        $from = $this->rows[$messageId]['status'];
        if (isset($changes['status']) && $changes['status'] !== $from) {
            if ($this->transitions !== null && !\in_array([$from, $changes['status']], $this->transitions, true)) {
                throw new \LogicException("{$from} -> {$changes['status']} is not in the lifecycle");
            }
            $this->moves[] = [$from, $changes['status']];
        }
        $this->rows[$messageId] = $changes + $this->rows[$messageId];
    }

    public function settings(WorkTransaction $tx): ?array
    {
        return $this->settingsRow;
    }

    public function saveSettings(WorkTransaction $tx, array $settings): void
    {
        $this->settingsRow = $settings;
    }

    public function purgeClosed(WorkTransaction $tx, Timestamp $before, int $limit): int
    {
        $n = 0;
        foreach ($this->rows as $id => $r) {
            if ($n < $limit && $r['closed_at'] !== null && Timestamp::parse($r['closed_at'])->value < $before->value) {
                unset($this->rows[$id]);
                $n++;
            }
        }

        return $n;
    }

    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array
    {
        return $this->requests["{$principalId}|{$operation}|{$keyHash}"] ?? null;
    }

    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void
    {
        $this->requests["{$principalId}|{$operation}|{$keyHash}"] = ['request_hash' => $requestHash, 'result' => $result];
    }
}
