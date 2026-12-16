<?php

declare(strict_types=1);

namespace SiloKit\Communications;

use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Time\Timestamp;

/**
 * The module's rows, inside a Core unit of work. A row is a contracts communications/message document
 * plus the internal fields `key_id`, `sealed` (binary or null), `admitted_at` and `claimed_at`, which
 * never leave the module. Postgres\PgMessageRecords is the implementation; Silo migration 0001 enforces
 * the lifecycle and the sealing rules again.
 *
 * @internal
 */
interface MessageRecords
{
    public const INTERNAL = ['key_id', 'sealed', 'admitted_at', 'claimed_at'];

    public function lock(WorkTransaction $tx, string $name): void;

    /** @param array<string, mixed> $row */
    public function insert(WorkTransaction $tx, array $row): void;

    /** @return array<string, mixed>|null the row */
    public function byId(WorkTransaction $tx, string $messageId): ?array;

    /**
     * Locks and returns the next message the worker should handle: queued, due for a retry, or left
     * `sending` since before $staleBefore (a worker died mid-send). Skips rows another worker holds.
     *
     * @return array<string, mixed>|null the row
     */
    public function nextDue(WorkTransaction $tx, Timestamp $now, Timestamp $staleBefore): ?array;

    /**
     * Locks and returns the message a provider accepted under this id, or null.
     *
     * @return array<string, mixed>|null the row
     */
    public function byProviderMessageId(WorkTransaction $tx, string $provider, string $providerMessageId): ?array;

    /** Messages admitted for this fingerprint and channel in [$from, $to). */
    public function admitted(WorkTransaction $tx, string $fingerprint, string $channel, Timestamp $from, Timestamp $to): int;

    /** @param array<string, mixed> $changes status, attempts, admitted_at, claimed_at, next_attempt_at, sent_at, closed_at, provider, provider_message_id, sealed (only to null), rendered_as, delivery_error_code, delivery_failed_at */
    public function update(WorkTransaction $tx, string $messageId, array $changes): void;

    /** @return array{daily_cap: int, retention_days: int, reason: string}|null */
    public function settings(WorkTransaction $tx): ?array;

    /** @param array{daily_cap: int, retention_days: int, reason: string} $settings */
    public function saveSettings(WorkTransaction $tx, array $settings): void;

    /** Removes closed messages closed before $before; returns how many. */
    public function purgeClosed(WorkTransaction $tx, Timestamp $before, int $limit): int;

    /** @return array{request_hash: string, result: array<string, mixed>}|null */
    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array;

    /** @param array<string, mixed> $result */
    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void;
}
