<?php

declare(strict_types=1);

namespace SiloKit\Communications;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Authentication\PersonPhones;
use SiloKit\Contracts\Channels\Conversations;
use SiloKit\Contracts\Communications\DeliveryFailures;
use SiloKit\Contracts\Communications\CommunicationRules;
use SiloKit\Contracts\Communications\Messages;
use SiloKit\Contracts\Communications\MessageTransport;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Communications\WhatsAppRules;
use SiloKit\Contracts\Communications\WhatsAppTransport;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Localization\LocaleRules;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identity\ErasureReport;
use SiloKit\Contracts\Identity\ErasureSubject;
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
 * A Silo's outbound email, SMS and WhatsApp (contracts Messages; D46, D60; rules communications.*).
 *
 * send() seals and queues in one unit of work and never calls a provider. deliverDue() is the worker:
 * it claims a message in one unit of work (expiry, the daily cap), opens and sends it outside any unit
 * of work, and records the outcome in another, erasing the sealed part when the message closes.
 *
 * Policy: SEND and READ on `message`; DELIVER and PURGE on `message` for the worker's operator;
 * CONFIGURE on `communication_settings`. Nothing this class audits, throws or publishes carries a
 * recipient or content (rule communications.audit); only the message record keeps the masked recipient.
 *
 * WhatsApp (D60 W6–W8): a message names the connection that sends it. module-channels (Conversations) holds the
 * connection, its templates and the 24-hour window; they are checked when the message is queued and again just
 * before the provider call, and a window that closed meanwhile gives the message up. A failure the provider
 * reports later is recorded on the sent message (DeliveryFailures, called by module-channels).
 *
 * A PERSON as recipient (D62, rule communications.person): an SMS or WhatsApp message may name a PERSON instead of an
 * address. module-auth (PersonPhones) finds their bound phone after SEND is authorized, and again just before the
 * provider call; the phone is never stored or sealed (the sealed part holds the PERSON's id), and a PERSON who cannot
 * be reached is refused with RECIPIENT_UNAVAILABLE at send, or gives the message up at delivery. Policy sees
 * `recipient_kind` (`address` or `person`) on SEND.
 */
final class MessageQueue implements Messages, DeliveryFailures
{
    private const PRODUCER = 'module-communications';
    private const FIELDS = ['channel', 'category', 'purpose', 'recipient', 'recipient_person_id', 'content', 'subject_ref', 'expires_at', 'locale', 'connection_id'];
    public const LEASE_SECONDS = 600;

    /** @var array<string, MessageTransport> channel => transport */
    private array $transports = [];
    /** @var array<string, WhatsAppTransport> provider => transport */
    private array $whatsApp = [];

    /**
     * @param iterable<MessageTransport> $transports
     * @param iterable<WhatsAppTransport> $whatsAppTransports
     * @param (\Closure(): ?Conversations)|null $conversations module-channels, looked up when first needed
     * @param (\Closure(): ?PersonPhones)|null $personPhones module-auth, looked up when first needed (D62)
     */
    public function __construct(
        private readonly SiloWork $work,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
        private readonly MessageRecords $records,
        private readonly Sealer $sealer,
        #[\SensitiveParameter] private readonly string $fingerprintKey,
        iterable $transports,
        iterable $whatsAppTransports = [],
        private readonly ?\Closure $conversations = null,
        private readonly ?\Closure $personPhones = null,
    ) {
        if (\strlen($fingerprintKey) < 32) {
            throw new \InvalidArgumentException('The fingerprint key has at least 32 bytes.');
        }
        foreach ($transports as $t) {
            $this->transports[$t->channel()] = $t;
        }
        foreach ($whatsAppTransports as $t) {
            $this->whatsApp[$t->provider()] = $t;
        }
    }

    public function send(SiloContext $context, #[\SensitiveParameter] array $request, IdempotencyKey $key): array
    {
        [$request, $recipient, $personId] = $this->sendRequest($request);
        // Keyed, so the stored hash reveals nothing about a code or a recipient.
        $requestHash = 'sha256:' . hash_hmac('sha256', CanonicalJson::encode(['request' => $request, 'recipient' => $recipient?->value()]), $this->fingerprintKey);
        $attributes = ['channel' => $request['channel'], 'category' => $request['category'], 'purpose' => $request['purpose'],
            'recipient_kind' => $personId === null ? 'address' : 'person'];
        if ($request['channel'] === 'whatsapp' || $personId !== null) {
            // Replay and Policy first, so only a caller allowed to send learns whether a window is open or a PERSON
            // reachable; then module-channels' and module-auth's checks, which are units of work of their own.
            $replay = $this->work->run($context, function (WorkTransaction $tx) use ($context, $attributes, $key, $requestHash): ?array {
                $this->records->lock($tx, 'sendMessage:' . $context->principal->id()->value . ':' . $key->hash());
                $replay = $this->replay($tx, $context, 'sendMessage', $key, $requestHash);
                if ($replay === null) {
                    $this->authorization->authorize(new PolicyRequest($context, 'SEND', 'message', null, $attributes), sensitive: true);
                }

                return $replay;
            });
            if ($replay !== null) {
                return $replay;
            }
            $conversations = null;
            if ($request['channel'] === 'whatsapp') {
                $conversations = $this->conversations() ?? throw ContractViolation::validation('WhatsApp needs module-channels.');
                $conversations->sendingConnection($context, Id::of(IdType::Connection, $request['connection_id']));
            }
            if ($personId !== null) {
                $recipient = $this->reach($context, $request, $personId, $conversations);
            }
            if ($conversations !== null) {
                $connectionId = Id::of(IdType::Connection, $request['connection_id']);
                WhatsAppRules::assertSendable($request['content'], $conversations->lastInboundAt($context, $connectionId, $recipient),
                    $this->clock->now()->toString(), $conversations->templates($context, $connectionId));
            }
        }
        \assert($recipient instanceof Recipient);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $request, $recipient, $personId, $attributes, $key, $requestHash): array {
            $this->records->lock($tx, 'sendMessage:' . $context->principal->id()->value . ':' . $key->hash());
            if (($replay = $this->replay($tx, $context, 'sendMessage', $key, $requestHash)) !== null) {
                return $replay;
            }
            $this->authorization->authorize(new PolicyRequest($context, 'SEND', 'message', null, $attributes), sensitive: true);
            $row = [
                'message_id' => Id::generate(IdType::Message)->value, 'silo_id' => $context->siloId->value, 'channel' => $request['channel'],
                'category' => $request['category'], 'purpose' => $request['purpose'], 'recipient_masked' => $recipient->masked(),
                'recipient_fingerprint' => $recipient->fingerprint($this->fingerprintKey), 'subject_ref' => $request['subject_ref'],
                'expires_at' => $request['expires_at'], 'status' => 'queued', 'attempts' => 0, 'provider' => null, 'provider_message_id' => null,
                'created_at' => $this->clock->now()->toString(), 'next_attempt_at' => null, 'sent_at' => null, 'closed_at' => null,
                'key_id' => $this->sealer->keyId(), 'admitted_at' => null, 'claimed_at' => null, 'locale' => $request['locale'],
                'connection_id' => $request['connection_id'] ?? null, 'rendered_as' => null, 'delivery_error' => null,
                'recipient_person_id' => $personId?->value,
            ];
            // A PERSON's phone is not sealed: the PERSON's id is, and the phone is found again at delivery.
            $row['sealed'] = $this->sealer->seal($row, $personId === null ? $recipient : null, $request['content']);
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
        if ($recipient === null) {
            // Addressed to a PERSON: their phone now, so a changed number is followed and a retired one never used.
            $phones = $this->personPhones();
            $recipient = $phones?->phoneOf($context, Id::of(IdType::Person, (string) $row['recipient_person_id']), $row['channel']);
            if ($recipient === null) {
                $this->work->run($context, function (WorkTransaction $tx) use ($context, $row, $phones): void {
                    $current = $this->records->byId($tx, $row['message_id']);
                    if ($current === null || $current['status'] !== 'sending') {
                        return;
                    }
                    $phones === null ? $this->failed($tx, $context, $current, 'module-auth is not booted.')
                        : $this->close($tx, $context, $current, 'given_up', 'recipient_unavailable: the PERSON has no bound phone now.');
                });

                return;
            }
        }
        $renderedAs = null;
        try {
            if ($row['channel'] === 'whatsapp') {
                [$provider, $providerId, $renderedAs] = $this->sendWhatsApp($context, $row, $recipient, $content);
            } else {
                $transport = $this->transports[$row['channel']] ?? throw new TransportFailure("No {$row['channel']} transport is configured.");
                $provider = $transport->provider();
                $providerId = $transport->send(new OutboundMessage(Id::of(IdType::Message, $row['message_id']), $recipient, $row['purpose'], $content));
            }
        } catch (TransportFailure $e) {
            $why = str_replace($recipient->value(), $recipient->masked(), $e->getMessage()); // a transport should never, but just in case
            $why = mb_substr($why . ($e->providerCode !== null ? " (provider code {$e->providerCode})" : ''), 0, 300);
            $this->work->run($context, function (WorkTransaction $tx) use ($context, $row, $e, $why): void {
                $current = $this->records->byId($tx, $row['message_id']);
                if ($current === null || $current['status'] !== 'sending') {
                    return;
                }
                $e->permanent ? $this->close($tx, $context, $current, 'given_up', $why) : $this->failed($tx, $context, $current, $why);
            });

            return;
        } catch (WindowClosed $e) {
            $this->work->run($context, function (WorkTransaction $tx) use ($context, $row, $e): void {
                $current = $this->records->byId($tx, $row['message_id']);
                if ($current !== null && $current['status'] === 'sending') {
                    $this->close($tx, $context, $current, 'given_up', $e->getMessage());
                }
            });

            return;
        }
        $this->work->run($context, function (WorkTransaction $tx) use ($context, $row, $provider, $providerId, $renderedAs): void {
            $current = $this->records->byId($tx, $row['message_id']);
            if ($current === null || $current['status'] !== 'sending') {
                return;
            }
            $now = $this->clock->now()->toString();
            $changes = ['status' => 'sent', 'provider' => $provider,
                'provider_message_id' => $providerId === null || $providerId === '' ? null : mb_substr($providerId, 0, 200),
                'sent_at' => $now, 'closed_at' => $now, 'sealed' => null];
            if ($renderedAs !== null) {
                $changes['rendered_as'] = $renderedAs;
            }
            $this->records->update($tx, $row['message_id'], $changes);
            $sent = self::contract($this->records->byId($tx, $row['message_id']));
            $this->event($tx, $context, 'MessageSent', $sent, self::eventData($sent) + ['attempts' => $sent['attempts']]);
        });
    }

    /**
     * Checks the connection, the window and the template again, then calls the provider (D60 W6, W7).
     *
     * @param array<string, mixed> $content
     * @return array{0: string, 1: ?string, 2: string} provider, provider message id, rendered_as
     * @throws TransportFailure|WindowClosed
     */
    private function sendWhatsApp(SiloContext $context, array $row, Recipient $recipient, #[\SensitiveParameter] array $content): array
    {
        $conversations = $this->conversations() ?? throw new TransportFailure('module-channels is not booted.');
        $connectionId = Id::of(IdType::Connection, (string) $row['connection_id']);
        try {
            $connection = $conversations->sendingConnection($context, $connectionId);
        } catch (SiloKitException $e) {
            // Paused: it may resume, so retry. Gone: retrying cannot help.
            throw new TransportFailure('The WhatsApp connection is ' . ($e->errorCode === ErrorCode::ResourceNotFound ? 'gone.' : 'paused.'),
                $e->errorCode === ErrorCode::ResourceNotFound);
        }
        $templates = $conversations->templates($context, $connectionId);
        try {
            WhatsAppRules::assertSendable($content, $conversations->lastInboundAt($context, $connectionId, $recipient), $this->clock->now()->toString(), $templates);
        } catch (SiloKitException $e) {
            if ($e->errorCode === ErrorCode::WhatsAppWindowClosed) {
                throw new WindowClosed('window_closed: the 24-hour window closed before the message could be sent.');
            }
            throw new TransportFailure('The template is no longer registered on the connection.', true);
        }
        if ($content['type'] === 'template') {
            foreach ($templates as $t) {
                if ($t['name'] === $content['name'] && $t['language'] === $content['language']) {
                    $content['provider_template_ref'] = $t['provider_template_ref'];
                }
            }
        }
        $transport = $this->whatsApp[$connection->provider] ?? throw new TransportFailure("No {$connection->provider} WhatsApp transport is configured.");
        $sent = $transport->send(new OutboundMessage(Id::of(IdType::Message, $row['message_id']), $recipient, $row['purpose'], $content, $connectionId), $connection);

        return [$transport->provider(), $sent->providerMessageId, $sent->renderedAs];
    }

    /**
     * Rule communications.whatsapp-failure: a failure the provider posted after accepting a message is recorded
     * once on the sent message; its status stays `sent`. An unknown or already recorded id is ignored, so a
     * provider's retried callback changes nothing.
     */
    public function recordDeliveryFailure(SiloContext $context, string $provider, string $providerMessageId, string $code, string $failedAt): void
    {
        if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $code) !== 1 || $providerMessageId === '' || \strlen($providerMessageId) > 200) {
            throw ContractViolation::validation('A delivery failure is {provider, provider message id, code, failed_at}.');
        }
        $failedAt = Timestamp::parse($failedAt)->toString();
        $this->work->run($context, function (WorkTransaction $tx) use ($context, $provider, $providerMessageId, $code, $failedAt): void {
            $row = $this->records->byProviderMessageId($tx, $provider, $providerMessageId);
            if ($row === null || $row['channel'] !== 'whatsapp' || $row['status'] !== 'sent' || $row['delivery_error'] !== null) {
                return;
            }
            $this->records->update($tx, $row['message_id'], ['delivery_error_code' => $code, 'delivery_failed_at' => $failedAt]);
            $tx->audit()->record($context, 'DELIVERY_FAILED', 'message', $row['message_id'], AuditResult::Failed, "Provider code {$code}.",
                ['delivery_error' => null], ['delivery_error' => ['code' => $code, 'failed_at' => $failedAt]]);
        });
    }

    private function conversations(): ?Conversations
    {
        return $this->conversations === null ? null : ($this->conversations)();
    }

    private function personPhones(): ?PersonPhones
    {
        return $this->personPhones === null ? null : ($this->personPhones)();
    }

    /**
     * Rule communications.person: the PERSON's bound phone, if they hold a PERSONA in this Silo or, on WhatsApp, have
     * written to the connection. One code for every refusal.
     *
     * @param array<string, mixed> $request
     * @throws SiloKitException RECIPIENT_UNAVAILABLE
     */
    private function reach(SiloContext $context, array $request, Id $personId, ?Conversations $conversations): Recipient
    {
        $phones = $this->personPhones() ?? throw ContractViolation::validation('Sending to a PERSON needs module-auth.');
        $phone = $phones->phoneOf($context, $personId, $request['channel']);
        $holds = $phone !== null && $phones->holdsPersona($context, $personId);
        $written = $phone !== null && !$holds && $conversations !== null
            && $conversations->lastInboundAt($context, Id::of(IdType::Connection, $request['connection_id']), $phone) !== null;
        CommunicationRules::assertPersonReachable($request['channel'], $phone !== null, $holds, $written);
        \assert($phone !== null);

        return $phone;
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

    /**
     * Rule communications.erasure (D68), inside the erasure's unit of work for this Silo. The PERSON's messages are
     * those naming them (recipient_person_id), those sent to an address Core gives in the subject (their phones and
     * recovery email from module-auth: phones erased last), and those sent to an address a message to them was sent
     * to (the fingerprints those messages recorded; after the final Hub step, a restored Silo has only these). Each gets `erased` as its
     * masked recipient and fingerprint; an open one is closed `dropped` with its sealed part erased and
     * MessageClosed published. Core audits the report (ERASE on the tombstone), so no message is audited on its own.
     * Safe to repeat.
     */
    public function erasePerson(WorkTransaction $tx, ErasureSubject $subject, string $eraser): ErasureReport
    {
        $given = array_map(fn (Recipient $r): string => $r->fingerprint($this->fingerprintKey), $subject->addresses);
        $q = $tx->connection()->prepare("SELECT message_id, status FROM communication_messages WHERE recipient_fingerprint <> 'erased'
            AND (recipient_person_id = :p OR recipient_fingerprint = ANY(CAST(:given AS text[])) OR recipient_fingerprint IN (SELECT recipient_fingerprint
                 FROM communication_messages WHERE recipient_person_id = :p2 AND recipient_fingerprint <> 'erased'))
            ORDER BY message_id FOR UPDATE");
        $q->execute(['p' => $subject->personId->value, 'p2' => $subject->personId->value, 'given' => '{' . implode(',', $given) . '}']);
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        \assert($subject->siloId !== null);
        [$dropped, $deIdentified] = [0, 0];
        $erase = $tx->connection()->prepare("UPDATE communication_messages SET recipient_masked = 'erased', recipient_fingerprint = 'erased' WHERE message_id = :id");
        foreach ($rows as $row) {
            if (\in_array($row['status'], ['queued', 'sending', 'retrying'], true)) {
                $this->records->update($tx, $row['message_id'], ['status' => 'dropped', 'closed_at' => $this->clock->now()->toString(),
                    'next_attempt_at' => null, 'claimed_at' => null, 'sealed' => null]);
                $closed = self::contract($this->records->byId($tx, $row['message_id']));
                $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), 'MessageClosed', 1, Scope::silo($subject->siloId), 'message',
                    $row['message_id'], 1, $this->clock->now(), self::PRODUCER, Id::generate(IdType::Correlation), $subject->tombstoneId->value, null,
                    self::eventData($closed) + ['status' => 'dropped']));
                ++$dropped;
            } else {
                ++$deIdentified;
            }
            $erase->execute(['id' => $row['message_id']]);
        }

        return (new ErasureReport($eraser))->erased('message', $dropped)->deIdentified('message', $deIdentified);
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
     * @return array{0: array<string, mixed>, 1: ?Recipient, 2: ?Id} the request without the recipient, and the recipient or the PERSON
     */
    private function sendRequest(#[\SensitiveParameter] array $r): array
    {
        if (array_diff(array_keys($r), self::FIELDS) !== []) {
            throw ContractViolation::validation('A send request is {channel, category, purpose, recipient or recipient_person_id, content, subject_ref, expires_at, locale, connection_id}.');
        }
        $channel = $r['channel'] ?? null;
        if (!\in_array($channel, ['email', 'sms', 'whatsapp'], true)) {
            throw ContractViolation::validation('The channel is email, sms or whatsapp.');
        }
        $connectionId = $r['connection_id'] ?? null;
        if ($channel === 'whatsapp' ? !\is_string($connectionId) : $connectionId !== null) {
            throw ContractViolation::validation('A WhatsApp message names its connection_id; email and SMS have none.');
        }
        if (!\in_array($r['category'] ?? null, ['transactional', 'operational'], true)) {
            throw ContractViolation::validation('The category is transactional or operational; marketing waits for consent and suppression.');
        }
        if (!\is_string($r['purpose'] ?? null) || preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $r['purpose']) !== 1) {
            throw ContractViolation::validation('A purpose is 2–64 lowercase letters, digits or underscores.');
        }
        $personId = null;
        $recipient = null;
        if (($r['recipient_person_id'] ?? null) !== null) {
            if (($r['recipient'] ?? null) !== null) {
                throw ContractViolation::validation('A message goes to an address or to a PERSON, not both.');
            }
            if ($channel === 'email') {
                throw ContractViolation::validation('Only an SMS or WhatsApp message is addressed to a PERSON.');
            }
            if (!\is_string($r['recipient_person_id']) || !str_starts_with($r['recipient_person_id'], 'per_')) {
                throw ContractViolation::validation('recipient_person_id is a PERSON id.');
            }
            $personId = Id::of(IdType::Person, $r['recipient_person_id']);
        } else {
            $recipient = Recipient::of($channel, \is_string($r['recipient'] ?? null) ? $r['recipient'] : '');
        }
        $content = $r['content'] ?? null;
        $text = static fn (mixed $v, int $max, bool $nullable = false): bool => ($nullable && $v === null) || (\is_string($v) && $v !== '' && mb_strlen($v) <= $max);
        $ok = \is_array($content) && match ($channel) {
            'email' => array_diff(array_keys($content), ['subject', 'text', 'html']) === [] && $text($content['subject'] ?? null, 200)
                && $text($content['text'] ?? null, 100000) && $text($content['html'] ?? null, 500000, true),
            'sms' => array_keys($content) === ['text'] && $text($content['text'], 1600),
            'whatsapp' => self::whatsAppContent($content, $text),
        };
        if (!$ok) {
            throw ContractViolation::validation(match ($channel) {
                'email' => 'Email content is {subject 1–200, text, html or null}.',
                'sms' => 'SMS content is {text 1–1600 characters}.',
                'whatsapp' => 'WhatsApp content is text, buttons (1–3), a list (1–10 rows) or a template, as contracts communications/whatsapp-content.',
            });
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

        $request = ['channel' => $channel, 'category' => $r['category'], 'purpose' => $r['purpose'], 'content' => $content, 'subject_ref' => $subject,
            'expires_at' => $expires, 'locale' => $locale];
        if ($channel === 'whatsapp') {
            $request['connection_id'] = Id::of(IdType::Connection, $connectionId)->value; // only WhatsApp's request hash carries it
        }
        if ($personId !== null) {
            $request['recipient_person_id'] = $personId->value; // only a PERSON's request hash carries it
        }

        return [$request, $recipient, $personId];
    }

    /**
     * Contracts communications/whatsapp-content. Unique ids are checked with the window (rule communications.whatsapp-content).
     *
     * @param array<string, mixed> $c
     * @param \Closure(mixed, int, bool=): bool $text
     */
    private static function whatsAppContent(#[\SensitiveParameter] array $c, \Closure $text): bool
    {
        $keys = array_keys($c);
        sort($keys);
        $items = static function (mixed $list, int $max, int $idMax, int $titleMax, bool $described) use ($text): bool {
            if (!\is_array($list) || !array_is_list($list) || $list === [] || \count($list) > $max) {
                return false;
            }
            foreach ($list as $i) {
                if (!\is_array($i) || array_diff(array_keys($i), $described ? ['id', 'title', 'description'] : ['id', 'title']) !== []
                    || !\is_string($i['id'] ?? null) || \strlen($i['id']) > $idMax || preg_match('/^[A-Za-z0-9_.:-]+$/D', $i['id']) !== 1
                    || !$text($i['title'] ?? null, $titleMax) || (\array_key_exists('description', $i) && !$text($i['description'], 72))) {
                    return false;
                }
            }

            return true;
        };

        return match ($c['type'] ?? null) {
            'text' => $keys === ['text', 'type'] && $text($c['text'], 4096),
            'buttons' => $keys === ['body', 'buttons', 'type'] && $text($c['body'], 1024) && $items($c['buttons'], 3, 256, 20, false),
            'list' => $keys === ['body', 'button_label', 'rows', 'type'] && $text($c['body'], 1024) && $text($c['button_label'], 20)
                && $items($c['rows'], 10, 200, 24, true),
            'template' => $keys === ['language', 'name', 'parameters', 'type'] && \is_string($c['name']) && preg_match('/^[a-z0-9_]{1,512}$/D', $c['name']) === 1
                && \is_string($c['language']) && preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/D', $c['language']) === 1
                && \is_array($c['parameters']) && array_is_list($c['parameters']) && \count($c['parameters']) <= 20
                && array_filter($c['parameters'], static fn (mixed $p): bool => !$text($p, 1024)) === [],
            default => false,
        };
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
