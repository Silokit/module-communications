<?php

declare(strict_types=1);

namespace SiloKit\Communications;

use SiloKit\Communications\Postgres\PgMessageRecords;
use SiloKit\Communications\Transport\LogTransport;
use SiloKit\Communications\Transport\SymfonyMailerTransport;
use SiloKit\Communications\Transport\SymfonyTexterTransport;
use SiloKit\Communications\Transport\WhatsApp\CurlWhatsAppHttp;
use SiloKit\Communications\Transport\WhatsApp\MetaWhatsAppTransport;
use SiloKit\Communications\Transport\WhatsApp\TwilioWhatsAppTransport;
use SiloKit\Contracts\Authentication\PersonPhones;
use SiloKit\Contracts\Channels\Conversations;
use SiloKit\Contracts\Communications\Messages;
use SiloKit\Contracts\Communications\MessageTransport;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Identity\ProvidesPersonErasers;
use SiloKit\Contracts\Module\Extension;
use SiloKit\Contracts\Module\HubServices;
use SiloKit\Contracts\Module\Provider;
use SiloKit\Contracts\Module\Services;

/**
 * Outbound email, SMS and WhatsApp as an application gets it (D46, D60): `$kit->extension('communications')->messages`,
 * booted by Core. Every call shares Core's units of work, Policy and Audit.
 *
 * Configuration (the `communications` section):
 *   transports: per channel, {type: mailer, from, provider?} or {type: texter, provider?} or, in
 *               development only, {type: log, path};
 *   sealing_key_id: the key id that seals new messages;
 * and at runtime, from the environment or a vault (vault://communications), never silokit.yaml:
 *   secrets.sealing: {key_id: secret ≥32 bytes, …} (earlier keys still open older messages),
 *   secrets.fingerprint: ≥32 bytes, secrets.dsn.email / secrets.dsn.sms: the provider DSNs.
 * WhatsApp needs no configuration here: the connection, its provider and its secrets are module-channels'
 * (`$kit->extension('channels')->conversations`, looked up when first needed); the Meta and Twilio adapters reach
 * graph.facebook.com and api.twilio.com over HTTPS.
 * A message addressed to a PERSON (D62) finds their phone through module-auth (`$kit->extension('auth')->personPhones`).
 * Nothing connects at boot: a provider is reached when the worker first sends.
 */
final class CommunicationsModule implements Provider, Extension, ProvidesPersonErasers
{
    private function __construct(public readonly Messages $messages)
    {
    }

    /** D68, rule communications.erasure. */
    public function personErasers(): array
    {
        return $this->messages instanceof MessageQueue ? [new CommunicationsPersonEraser($this->messages)] : [];
    }

    public static function name(): string
    {
        return 'communications';
    }

    public static function after(): array
    {
        return ['security'];
    }

    public static function boot(Services $services): Extension
    {
        $config = $services->config();
        $secrets = \is_array($config['secrets'] ?? null) ? $config['secrets'] : [];
        $sealing = $secrets['sealing'] ?? null;
        $keyId = $config['sealing_key_id'] ?? null;
        $fingerprint = $secrets['fingerprint'] ?? null;
        if (!\is_array($sealing) || !\is_string($keyId) || !\is_string($fingerprint)) {
            throw ContractViolation::validation('communications needs sealing_key_id, secrets.sealing and secrets.fingerprint (from a vault).');
        }
        $transports = self::transports($config, $secrets, $services->environment());
        try {
            $conversations = $services instanceof HubServices
                ? static function () use ($services): ?Conversations {
                    $c = $services->extension('channels');
                    $conversations = $c !== null && property_exists($c, 'conversations') ? $c->conversations : null;

                    return $conversations instanceof Conversations ? $conversations : null;
                }
                : null;
            // A PERSON as recipient (D62): module-auth boots after this module, so it is looked up when first needed.
            $personPhones = $services instanceof HubServices
                ? static function () use ($services): ?PersonPhones {
                    $a = $services->extension('auth');
                    $phones = $a !== null && property_exists($a, 'personPhones') ? $a->personPhones : null;

                    return $phones instanceof PersonPhones ? $phones : null;
                }
                : null;
            $http = \function_exists('curl_init') ? new CurlWhatsAppHttp() : null;
            $whatsApp = $http === null ? [] : [new MetaWhatsAppTransport($http), new TwilioWhatsAppTransport($http)];

            return new self(new MessageQueue($services->work(), $services->authorization(), $services->clock(), new PgMessageRecords(),
                new Sealer($sealing, $keyId), $fingerprint, $transports, $whatsApp, $conversations, $personPhones));
        } catch (\InvalidArgumentException $e) {
            throw ContractViolation::validation($e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $secrets
     * @return list<MessageTransport>
     */
    public static function transports(array $config, #[\SensitiveParameter] array $secrets, string $environment): array
    {
        $out = [];
        foreach (\is_array($config['transports'] ?? null) ? $config['transports'] : [] as $channel => $t) {
            if (!\in_array($channel, ['email', 'sms'], true) || !\is_array($t)) {
                throw ContractViolation::validation('communications.transports has an entry per channel: email, sms.');
            }
            $dsn = $secrets['dsn'][$channel] ?? null;
            $provider = $t['provider'] ?? null;
            $out[] = match ($t['type'] ?? null) {
                'log' => $environment === 'development' && \is_string($t['path'] ?? null)
                    ? new LogTransport($channel, $t['path'])
                    : throw ContractViolation::validation('The log transport writes message content to a file: development only, with a path.'),
                'mailer' => $channel === 'email' && \is_string($dsn) && \is_string($t['from'] ?? null)
                    ? new SymfonyMailerTransport($dsn, $t['from'], \is_string($provider) ? $provider : 'mailer')
                    : throw ContractViolation::validation('A mailer transport is for email, with a from address and secrets.dsn.email.'),
                'texter' => $channel === 'sms' && \is_string($dsn)
                    ? new SymfonyTexterTransport($dsn, \is_string($provider) ? $provider : 'texter')
                    : throw ContractViolation::validation('A texter transport is for sms, with secrets.dsn.sms.'),
                default => throw ContractViolation::validation("Unknown {$channel} transport type."),
            };
        }

        return $out;
    }
}
