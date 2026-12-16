<?php

declare(strict_types=1);

namespace SiloKit\Communications\Postgres;

use SiloKit\Communications\MessageRecords;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Time\Timestamp;

/**
 * Messages in the Silo database (Silo migration 0001), through Core's unit of work: row-level security
 * scopes every statement to the context Silo, and the table's checks and trigger refuse what the rules
 * forbid (a closed message with a sealed part, a backward move, a rewritten recipient).
 *
 * @internal
 */
final class PgMessageRecords implements MessageRecords
{
    private const COLUMNS = 'message_id, silo_id, channel, category, purpose, recipient_masked, recipient_fingerprint, subject_ref_type,
        subject_ref_id, expires_at, status, attempts, provider, provider_message_id, created_at, next_attempt_at, sent_at, closed_at,
        key_id, sealed, admitted_at, claimed_at, locale, connection_id, rendered_as, delivery_error_code, delivery_failed_at, recipient_person_id';
    private const UPDATABLE = ['status', 'attempts', 'admitted_at', 'claimed_at', 'next_attempt_at', 'sent_at', 'closed_at', 'provider',
        'provider_message_id', 'sealed', 'rendered_as', 'delivery_error_code', 'delivery_failed_at'];

    public function lock(WorkTransaction $tx, string $name): void
    {
        $tx->connection()->prepare("SELECT pg_advisory_xact_lock(hashtextextended('silokit.communications:' || silokit_current_silo() || ':' || :n, 0))")
            ->execute(['n' => $name]);
    }

    public function insert(WorkTransaction $tx, array $row): void
    {
        $q = $tx->connection()->prepare('INSERT INTO communication_messages (message_id, channel, category, purpose, recipient_masked,
                recipient_fingerprint, subject_ref_type, subject_ref_id, expires_at, created_at, key_id, sealed, locale, connection_id, recipient_person_id)
            VALUES (:id, :channel, :category, :purpose, :masked, :fingerprint, :ref_type, :ref_id, :expires, :created, :key_id, :sealed, :locale, :connection, :person)');
        foreach (['id' => $row['message_id'], 'channel' => $row['channel'], 'category' => $row['category'], 'purpose' => $row['purpose'],
            'masked' => $row['recipient_masked'], 'fingerprint' => $row['recipient_fingerprint'], 'ref_type' => $row['subject_ref']['ref_type'] ?? null,
            'ref_id' => $row['subject_ref']['ref_id'] ?? null, 'expires' => $row['expires_at'], 'created' => $row['created_at'], 'key_id' => $row['key_id'], 'locale' => $row['locale'] ?? null,
            'connection' => $row['connection_id'] ?? null, 'person' => $row['recipient_person_id'] ?? null] as $k => $v) {
            $q->bindValue($k, $v);
        }
        $q->bindValue('sealed', $row['sealed'], \PDO::PARAM_LOB);
        $q->execute();
    }

    public function byId(WorkTransaction $tx, string $messageId): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::COLUMNS . ' FROM communication_messages WHERE message_id = :id');
        $q->execute(['id' => $messageId]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::toRow($row);
    }

    public function nextDue(WorkTransaction $tx, Timestamp $now, Timestamp $staleBefore): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::COLUMNS . " FROM communication_messages
            WHERE status = 'queued' OR (status = 'retrying' AND next_attempt_at <= :now) OR (status = 'sending' AND claimed_at < :stale)
            ORDER BY coalesce(next_attempt_at, created_at), message_id LIMIT 1 FOR UPDATE SKIP LOCKED");
        $q->execute(['now' => $now->toString(), 'stale' => $staleBefore->toString()]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::toRow($row);
    }

    public function byProviderMessageId(WorkTransaction $tx, string $provider, string $providerMessageId): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::COLUMNS . ' FROM communication_messages
            WHERE provider = :p AND provider_message_id = :id ORDER BY message_id LIMIT 1 FOR UPDATE');
        $q->execute(['p' => $provider, 'id' => $providerMessageId]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::toRow($row);
    }

    public function admitted(WorkTransaction $tx, string $fingerprint, string $channel, Timestamp $from, Timestamp $to): int
    {
        $q = $tx->connection()->prepare('SELECT count(*) FROM communication_messages
            WHERE recipient_fingerprint = :f AND channel = :c AND admitted_at >= :from AND admitted_at < :to');
        $q->execute(['f' => $fingerprint, 'c' => $channel, 'from' => $from->toString(), 'to' => $to->toString()]);

        return (int) $q->fetchColumn();
    }

    public function update(WorkTransaction $tx, string $messageId, array $changes): void
    {
        if ($changes === [] || array_diff(array_keys($changes), self::UPDATABLE) !== []) {
            throw new \LogicException('Only lifecycle fields change.');
        }
        if (\array_key_exists('sealed', $changes) && $changes['sealed'] !== null) {
            throw new \LogicException('A sealed part is only ever erased.');
        }
        $set = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($changes)));
        $u = $tx->connection()->prepare("UPDATE communication_messages SET {$set} WHERE message_id = :message_id");
        $u->execute($changes + ['message_id' => $messageId]);
        if ($u->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The message changed meanwhile.');
        }
    }

    public function settings(WorkTransaction $tx): ?array
    {
        $row = $tx->connection()->query('SELECT daily_cap, retention_days, reason FROM communication_settings')->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['daily_cap' => (int) $row['daily_cap'], 'retention_days' => (int) $row['retention_days'], 'reason' => $row['reason']];
    }

    public function saveSettings(WorkTransaction $tx, array $settings): void
    {
        $tx->connection()->prepare('INSERT INTO communication_settings (daily_cap, retention_days, reason) VALUES (:cap, :days, :reason)
            ON CONFLICT (silo_id) DO UPDATE SET daily_cap = EXCLUDED.daily_cap, retention_days = EXCLUDED.retention_days,
                reason = EXCLUDED.reason, updated_at = now()')
            ->execute(['cap' => $settings['daily_cap'], 'days' => $settings['retention_days'], 'reason' => $settings['reason']]);
    }

    public function purgeClosed(WorkTransaction $tx, Timestamp $before, int $limit): int
    {
        $q = $tx->connection()->prepare('DELETE FROM communication_messages WHERE message_id IN (
            SELECT message_id FROM communication_messages WHERE closed_at < :before ORDER BY closed_at, message_id LIMIT :n)');
        $q->bindValue('before', $before->toString());
        $q->bindValue('n', $limit, \PDO::PARAM_INT);
        $q->execute();

        return $q->rowCount();
    }

    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array
    {
        $q = $tx->connection()->prepare('SELECT request_hash, result::text AS result FROM communication_requests
            WHERE principal_id = :p AND operation = :o AND key_hash = :k');
        $q->execute(['p' => $principalId, 'o' => $operation, 'k' => $keyHash]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['request_hash' => $row['request_hash'], 'result' => json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR)];
    }

    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void
    {
        $tx->connection()->prepare('INSERT INTO communication_requests (principal_id, operation, key_hash, request_hash, result)
            VALUES (:p, :o, :k, :r, :result::jsonb)')->execute([
            'p' => $principalId, 'o' => $operation, 'k' => $keyHash, 'r' => $requestHash,
            'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function toRow(array $r): array
    {
        $ts = static fn (?string $v): ?string => $v === null ? null : Timestamp::fromDateTime(new \DateTimeImmutable($v))->toString();
        $sealed = $r['sealed'];
        if (\is_resource($sealed)) {
            $sealed = stream_get_contents($sealed);
        }

        return [
            'message_id' => $r['message_id'], 'silo_id' => $r['silo_id'], 'channel' => $r['channel'], 'category' => $r['category'],
            'purpose' => $r['purpose'], 'recipient_masked' => $r['recipient_masked'], 'recipient_fingerprint' => $r['recipient_fingerprint'],
            'subject_ref' => $r['subject_ref_type'] === null ? null : ['ref_type' => $r['subject_ref_type'], 'ref_id' => $r['subject_ref_id']],
            'expires_at' => $ts($r['expires_at']), 'status' => $r['status'], 'attempts' => (int) $r['attempts'], 'provider' => $r['provider'],
            'provider_message_id' => $r['provider_message_id'], 'created_at' => $ts($r['created_at']), 'next_attempt_at' => $ts($r['next_attempt_at']),
            'sent_at' => $ts($r['sent_at']), 'closed_at' => $ts($r['closed_at']),
            'key_id' => $r['key_id'], 'sealed' => \is_string($sealed) ? $sealed : null, 'admitted_at' => $ts($r['admitted_at']), 'claimed_at' => $ts($r['claimed_at']),
            'locale' => $r['locale'], 'connection_id' => $r['connection_id'], 'rendered_as' => $r['rendered_as'],
            'delivery_error' => $r['delivery_error_code'] === null ? null : ['code' => $r['delivery_error_code'], 'failed_at' => $ts($r['delivery_failed_at'])],
            'recipient_person_id' => $r['recipient_person_id'],
        ];
    }
}
