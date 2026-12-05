<?php

declare(strict_types=1);

namespace SiloKit\Communications;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Communications\CommunicationRules;
use SiloKit\Contracts\Communications\Messages;
use SiloKit\Contracts\Communications\MessageTransport;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Localization\LocaleRules;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;

/**
 * A Silo's outbound email and SMS (contracts Messages; D46; rules communications.*).
 *
 * send() seals and queues in one unit of work and never calls a provider. deliverDue() is the worker:
 * it claims a message in one unit of work (expiry, the daily cap), opens and sends it outside any unit
 * of work, and records the outcome in another, erasing the sealed part when the message closes.
 *
 * Policy: SEND and READ on `message`; DELIVER and PURGE on `message` for the worker's operator;
 * CONFIGURE on `communication_settings`. Nothing this class audits, throws or publishes carries a
 * recipient or content (rule communications.audit); only the message record keeps the masked recipient.
 */
final class MessageQueue implements Messages
{
    private const PRODUCER = 'module-communications';
    private const FIELDS = ['channel', 'category', 'purpose', 'recipient', 'content', 'subject_ref', 'expires_at', 'locale'];
    public const LEASE_SECONDS = 600;

    /** @var array<string, MessageTransport> channel => transport */
    private array $transports = [];

    /** @param iterable<MessageTransport> $transports */
    public function __construct(
        private readonly SiloWork $work,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
        private readonly MessageRecords $records,
        private readonly Sealer $sealer,
        #[\SensitiveParameter] private readonly string $fingerprintKey,
        iterable $transports,
    ) {
        if (\strlen($fingerprintKey) < 32) {
            throw new \InvalidArgumentException('The fingerprint key has at least 32 bytes.');
        }
        foreach ($transports as $t) {
            $this->transports[$t->channel()] = $t;
        }
    }

    public function send(SiloContext $context, #[\SensitiveParameter] array $request, IdempotencyKey $key): array
    {
        [$request, $recipient] = $this->sendRequest($request);
        // Keyed, so the stored hash reveals nothing about a code or a recipient.
        $requestHash = 'sha256:' . hash_hmac('sha256', CanonicalJson::encode(['request' => $request, 'recipient' => $recipient->value()]), $this->fingerprintKey);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $request, $recipient, $key, $requestHash): array {
            $this->records->lock($tx, 'sendMessage:' . $context->principal->id()->value . ':' . $key->hash());
            if (($replay = $this->replay($tx, $context, 'sendMessage', $key, $requestHash)) !== null) {
                return $replay;
            }
            $this->authorization->authorize(new PolicyRequest($context, 'SEND', 'message', null,
                ['channel' => $request['channel'], 'category' => $request['category'], 'purpose' => $request['purpose']]), sensitive: true);
            $row = [
                'message_id' => Id::generate(IdType::Message)->value, 'silo_id' => $context->siloId->value, 'channel' => $request['channel'],
                'category' => $request['category'], 'purpose' => $request['purpose'], 'recipient_masked' => $recipient->masked(),
                'recipient_fingerprint' => $recipient->fingerprint($this->fingerprintKey), 'subject_ref' => $request['subject_ref'],
                'expires_at' => $request['expires_at'], 'status' => 'queued', 'attempts' => 0, 'provider' => null, 'provider_message_id' => null,
                'created_at' => $this->clock->now()->toString(), 'next_attempt_at' => null, 'sent_at' => null, 'closed_at' => null,
                'key_id' => $this->sealer->keyId(), 'admitted_at' => null, 'claimed_at' => null, 'locale' => $request['locale'],
            ];
            $row['sealed'] = $this->sealer->seal($row, $recipient, $request['content']);
            $this->records->insert($tx, $row);
            $message = self::contract($this->records->byId($tx, $row['message_id']) ?? $row);
            $tx->audit()->record($context, 'SEND', 'message', $message['message_id'], AuditResult::Success, null, null,
                ['channel' => $message['channel'], 'category' => $message['category'], 'purpose' => $message['purpose']]);
            $this->records->saveRequest($tx, $context->principal->id()->value, 'sendMessage', $key->hash(), $requestHash, $message);

            return $message;
        });
    }

    public function message(SiloContext $context, Id $messageId): array
    {
        if ($messageId->type !== IdType::Message) {
            throw ContractViolation::validation('A message id is required.');
        }

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $messageId): array {
            $row = $this->records->byId($tx, $messageId->value) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'No such message in this Silo.');
            $this->authorization->authorize(new PolicyRequest($context, 'READ', 'message', $row['message_id'],
                ['channel' => $row['channel'], 'category' => $row['category'], 'purpose' => $row['purpose']]));

            return self::contract($row);
        });
    }

    public function setSettings(SiloContext $context, array $settings, IdempotencyKey $key): array
    {
        $keys = array_keys($settings);
        sort($keys);
        if ($keys !== ['daily_cap', 'reason', 'retention_days'] || !\is_int($settings['daily_cap']) || $settings['daily_cap'] < 1 || $settings['daily_cap'] > 1000
            || !\is_int($settings['retention_days']) || $settings['retention_days'] < 1 || $settings['retention_days'] > 3650
            || !\is_string($settings['reason']) || trim($settings['reason']) === '' || preg_match('/^.{1,500}$/Dsu', $settings['reason']) !== 1) {
            throw ContractViolation::validation('Settings are {daily_cap 1–1000, retention_days 1–3650, reason}.');
        }
        $settings = ['daily_cap' => $settings['daily_cap'], 'retention_days' => $settings['retention_days'], 'reason' => $settings['reason']];
        $requestHash = CanonicalJson::digest($settings);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $settings, $key, $requestHash): array {
            $this->records->lock($tx, 'setCommunicationSettings:' . $context->principal->id()->value . ':' . $key->hash());
            if (($replay = $this->replay($tx, $context, 'setCommunicationSettings', $key, $requestHash)) !== null) {
                return $replay;
            }
            $this->authorization->authorize(new PolicyRequest($context, 'CONFIGURE', 'communication_settings', null), sensitive: true);
            $before = $this->settings($tx);
            $this->records->saveSettings($tx, $settings);
            $tx->audit()->record($context, 'CONFIGURE', 'communication_settings', null, AuditResult::Success, $settings['reason'],
                array_diff_key($before, ['reason' => 1]), array_diff_key($settings, ['reason' => 1]));
            $this->records->saveRequest($tx, $context->principal->id()->value, 'setCommunicationSettings', $key->hash(), $requestHash, $settings);

            return $settings;
        });
    }

    public function deliverDue(SiloContext $context, int $limit = 50): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw ContractViolation::validation('Deliver 1–1000 messages at a time.');
        }
        $this->work->run($context, fn (WorkTransaction $tx) => $this->authorization->authorize(new PolicyRequest($context, 'DELIVER', 'message', null)));
        $handled = 0;
        while ($handled < $limit && ($claim = $this->claim($context)) !== null) {
            $handled++;
            if ($claim['status'] !== 'sending') {
                continue; // closed or rescheduled while claiming
            }
            $this->attempt($context, $claim);
        }

        return $handled;
    }

    public function purgeClosed(SiloContext $context, int $limit = 500): int
    {
        if ($limit < 1 || $limit > 10000) {
            throw ContractViolation::validation('Purge 1–10000 records at a time.');
        }

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $limit): int {
            $this->authorization->authorize(new PolicyRequest($context, 'PURGE', 'message', null), sensitive: true);
            $before = Timestamp::fromDateTime($this->clock->now()->value->modify('-' . $this->settings($tx)['retention_days'] . ' days'));

            return $this->records->purgeClosed($tx, $before, $limit);
        });
    }

    /**
     * One unit of work: takes the next due message and decides what happens to it before any provider
     * call: a stale `sending` counts as a failed attempt; an expired message closes; a first claim over
     * the cap closes `suppressed`; otherwise it becomes `sending`.
     *
     * @return array<string, mixed>|null the row as it now stands
     */
    private function claim(SiloContext $context): ?array
    {
        return $this->work->run($context, function (WorkTransaction $tx) use ($context): ?array {
            $now = $this->clock->now();
            $row = $this->records->nextDue($tx, $now, Timestamp::fromDateTime($now->value->modify('-' . self::LEASE_SECONDS . ' seconds')));
            if ($row === null) {
                return null;
            }
            if ($row['status'] === 'sending') {
                return $this->failed($tx, $context, $row, 'The worker stopped during the send.');
            }
            if ($row['expires_at'] !== null && Timestamp::parse($row['expires_at'])->value <= $now->value) {
                return $this->close($tx, $context, $row, 'expired');
            }
            $changes = ['status' => 'sending', 'attempts' => $row['attempts'] + 1, 'claimed_at' => $now->toString(), 'next_attempt_at' => null];
            if ($row['status'] === 'queued') {
                $day = $now->value->setTime(0, 0);
                $today = $this->records->admitted($tx, $row['recipient_fingerprint'], $row['channel'], Timestamp::fromDateTime($day),
                    Timestamp::fromDateTime($day->modify('+1 day')));
                if (!CommunicationRules::capAdmits($today, $this->settings($tx)['daily_cap'])) {
                    return $this->close($tx, $context, $row, 'suppressed', 'Over the daily cap for this recipient.');
                }
                $changes['admitted_at'] = $now->toString();
            }
            $this->records->update($tx, $row['message_id'], $changes);

            return $this->records->byId($tx, $row['message_id']);
        });
    }

    /** Opens, sends outside any unit of work, records the outcome. @param array<string, mixed> $row */
    private function attempt(SiloContext $context, array $row): void
    {
        $opened = $row['sealed'] === null ? null : $this->sealer->open($row, $row['sealed']);
        if ($opened === null) {
            $this->work->run($context, fn (WorkTransaction $tx) => $this->close($tx, $context, $this->records->byId($tx, $row['message_id']), 'dropped',
                'The sealed part could not be opened.'));

            return;
        }
        [$recipient, $content] = $opened;
        try {
            $transport = $this->transports[$row['channel']] ?? throw new TransportFailure("No {$row['channel']} transport is configured.");
            $providerId = $transport->send(new OutboundMessage(Id::of(IdType::Message, $row['message_id']), $recipient, $row['purpose'], $content));
        } catch (TransportFailure $e) {
            $why = str_replace($recipient->value(), $recipient->masked(), $e->getMessage()); // a transport should never, but just in case
            $this->work->run($context, fn (WorkTransaction $tx) => $this->failed($tx, $context, $this->records->byId($tx, $row['message_id']), mb_substr($why, 0, 300)));

            return;
        }
        $this->work->run($context, function (WorkTransaction $tx) use ($context, $row, $transport, $providerId): void {
            $current = $this->records->byId($tx, $row['message_id']);
            if ($current === null || $current['status'] !== 'sending') {
                return;
            }
            $now = $this->clock->now()->toString();
            $this->records->update($tx, $row['message_id'], ['status' => 'sent', 'provider' => $transport->provider(),
                'provider_message_id' => $providerId === null || $providerId === '' ? null : mb_substr($providerId, 0, 200),
                'sent_at' => $now, 'closed_at' => $now, 'sealed' => null]);
            $sent = self::contract($this->records->byId($tx, $row['message_id']));
            $this->event($tx, $context, 'MessageSent', $sent, self::eventData($sent) + ['attempts' => $sent['attempts']]);
        });
    }

    /** A failed attempt: retry with backoff, or give up (rule communications.retry). */
    private function failed(WorkTransaction $tx, SiloContext $context, array $row, string $why): array
    {
        $delay = CommunicationRules::retryDelay(max(1, $row['attempts']));
        if ($delay === null) {
            return $this->close($tx, $context, $row, 'given_up', $why);
        }
        $this->records->update($tx, $row['message_id'], ['status' => 'retrying', 'claimed_at' => null,
            'next_attempt_at' => Timestamp::fromDateTime($this->clock->now()->value->modify("+{$delay} seconds"))->toString()]);

        return $this->records->byId($tx, $row['message_id']);
    }

    /** Closes a message: erases its sealed part, audits what must be audited, publishes MessageClosed. */
    private function close(WorkTransaction $tx, SiloContext $context, array $row, string $status, ?string $why = null): array
    {
        $this->records->update($tx, $row['message_id'], ['status' => $status, 'closed_at' => $this->clock->now()->toString(), 'next_attempt_at' => null,
            'claimed_at' => null, 'sealed' => null]);
        $closed = self::contract($this->records->byId($tx, $row['message_id']));
        if ($status !== 'expired') {
            $tx->audit()->record($context, ['given_up' => 'GIVE_UP', 'suppressed' => 'SUPPRESS', 'dropped' => 'DROP'][$status], 'message',
                $closed['message_id'], AuditResult::Failed, $why, ['status' => $row['status']], ['status' => $status]);
        }
        $this->event($tx, $context, 'MessageClosed', $closed, self::eventData($closed) + ['status' => $status]);

        return $closed;
    }

    /** @return array{daily_cap: int, retention_days: int, reason: string} */
    private function settings(WorkTransaction $tx): array
    {
        return $this->records->settings($tx)
            ?? ['daily_cap' => CommunicationRules::DEFAULT_DAILY_CAP, 'retention_days' => CommunicationRules::DEFAULT_RETENTION_DAYS, 'reason' => 'Defaults (D46).'];
    }

    /** @return array<string, mixed>|null */
    private function replay(WorkTransaction $tx, SiloContext $context, string $operation, IdempotencyKey $key, string $requestHash): ?array
    {
        $prior = $this->records->request($tx, $context->principal->id()->value, $operation, $key->hash());
        if ($prior === null) {
            return null;
        }
        if (!hash_equals($prior['request_hash'], $requestHash)) {
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different request.');
        }

        return $prior['result'];
    }

    private function event(WorkTransaction $tx, SiloContext $context, string $type, array $message, array $data): void
    {
        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), $type, 1, Scope::silo($context->siloId), 'message', $message['message_id'],
            1, $this->clock->now(), self::PRODUCER, $context->correlationId, null, $context->requestId, $data));
    }

    /**
     * Checks a communications/send-request; refuses marketing, templates and anything the server decides.
     *
     * @param array<string, mixed> $r
     * @return array{0: array<string, mixed>, 1: Recipient} the request without the recipient, and the recipient
     */
    private function sendRequest(#[\SensitiveParameter] array $r): array
    {
        if (array_diff(array_keys($r), self::FIELDS) !== []) {
            throw ContractViolation::validation('A send request is {channel, category, purpose, recipient, content, subject_ref, expires_at, locale}.');
        }
        $channel = $r['channel'] ?? null;
        if (!\in_array($channel, ['email', 'sms'], true)) {
            throw ContractViolation::validation('The channel is email or sms.');
        }
        if (!\in_array($r['category'] ?? null, ['transactional', 'operational'], true)) {
            throw ContractViolation::validation('The category is transactional or operational; marketing waits for consent and suppression.');
        }
        if (!\is_string($r['purpose'] ?? null) || preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $r['purpose']) !== 1) {
            throw ContractViolation::validation('A purpose is 2–64 lowercase letters, digits or underscores.');
        }
        $recipient = Recipient::of($channel, \is_string($r['recipient'] ?? null) ? $r['recipient'] : '');
        $content = $r['content'] ?? null;
        $text = static fn (mixed $v, int $max, bool $nullable = false): bool => ($nullable && $v === null) || (\is_string($v) && $v !== '' && mb_strlen($v) <= $max);
        $ok = \is_array($content) && ($channel === 'email'
            ? array_diff(array_keys($content), ['subject', 'text', 'html']) === [] && $text($content['subject'] ?? null, 200)
                && $text($content['text'] ?? null, 100000) && $text($content['html'] ?? null, 500000, true)
            : array_keys($content) === ['text'] && $text($content['text'], 1600));
        if (!$ok) {
            throw ContractViolation::validation($channel === 'email' ? 'Email content is {subject 1–200, text, html or null}.' : 'SMS content is {text 1–1600 characters}.');
        }
        if ($channel === 'email') {
            $content += ['html' => null];
        }
        $subject = ($r['subject_ref'] ?? null) === null ? null : \SiloKit\Contracts\Storage\SubjectRef::fromContract(\is_array($r['subject_ref']) ? $r['subject_ref'] : [])->toContract();
        $expires = null;
        if (($r['expires_at'] ?? null) !== null) {
            $at = Timestamp::parse(\is_string($r['expires_at']) ? $r['expires_at'] : '');
            if ($at->value <= $this->clock->now()->value) {
                throw ContractViolation::validation('A message expires in the future.');
            }
            $expires = $at->toString();
        }

        // The locale the application rendered the text in (rule localization.messages): canonical, not sealed.
        $locale = $r['locale'] ?? null;
        if ($locale !== null && (!\is_string($locale) || LocaleRules::canonical($locale) !== $locale)) {
            throw ContractViolation::validation('A message locale is a canonical locale, language[-Script][-REGION], or null.');
        }

        return [['channel' => $channel, 'category' => $r['category'], 'purpose' => $r['purpose'], 'content' => $content, 'subject_ref' => $subject,
            'expires_at' => $expires, 'locale' => $locale], $recipient];
    }

    /** @return array<string, mixed> contracts communications/message */
    private static function contract(array $row): array
    {
        return array_diff_key($row, array_flip(MessageRecords::INTERNAL));
    }

    /** @return array<string, mixed> MessageSent/MessageClosed data: never a recipient or content */
    private static function eventData(array $m): array
    {
        return ['message_id' => $m['message_id'], 'channel' => $m['channel'], 'category' => $m['category'], 'purpose' => $m['purpose'], 'subject_ref' => $m['subject_ref']];
    }
}
