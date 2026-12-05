<?php

declare(strict_types=1);

namespace SiloKit\Communications;

use SiloKit\Communications\Postgres\PgMessageRecords;
use SiloKit\Communications\Transport\LogTransport;
use SiloKit\Communications\Transport\SymfonyMailerTransport;
use SiloKit\Communications\Transport\SymfonyTexterTransport;
use SiloKit\Contracts\Communications\Messages;
use SiloKit\Contracts\Communications\MessageTransport;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Module\Extension;
use SiloKit\Contracts\Module\Provider;
use SiloKit\Contracts\Module\Services;

/**
 * Outbound email and SMS as an application gets it (D46): `$kit->extension('communications')->messages`,
 * booted by Core. Every call shares Core's units of work, Policy and Audit.
 *
 * Configuration (the `communications` section):
 *   transports: per channel, {type: mailer, from, provider?} or {type: texter, provider?} or, in
 *               development only, {type: log, path};
 *   sealing_key_id: the key id that seals new messages;
 * and at runtime, from the environment or a vault (vault://communications), never silokit.yaml:
 *   secrets.sealing: {key_id: secret ≥32 bytes, …} (earlier keys still open older messages),
 *   secrets.fingerprint: ≥32 bytes, secrets.dsn.email / secrets.dsn.sms: the provider DSNs.
 * Nothing connects at boot: a provider is reached when the worker first sends.
 */
final class CommunicationsModule implements Provider, Extension
{
    private function __construct(public readonly Messages $messages)
    {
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
            return new self(new MessageQueue($services->work(), $services->authorization(), $services->clock(), new PgMessageRecords(),
                new Sealer($sealing, $keyId), $fingerprint, $transports));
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
