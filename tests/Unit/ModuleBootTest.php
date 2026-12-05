<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Communications\CommunicationsModule;
use SiloKit\Communications\MessageQueue;
use SiloKit\Communications\Tests\Doubles\Authorizer;
use SiloKit\Communications\Tests\Doubles\Clock;
use SiloKit\Communications\Tests\Doubles\InMemoryMessageRecords;
use SiloKit\Communications\Tests\Doubles\Work;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Module\Services;

/** CommunicationsModule::boot: what it needs from configuration and the vault, and that it connects to nothing. */
final class ModuleBootTest extends TestCase
{
    private const GOOD = ['sealing_key_id' => 'k1', 'transports' => ['sms' => ['type' => 'texter', 'provider' => 'twilio']],
        'secrets' => ['sealing' => ['k1' => 'sealing-secret-0123456789abcdefghijkl'], 'fingerprint' => 'fingerprint-0123456789abcdefghijklmn',
            'dsn' => ['sms' => 'null://null']]];

    public function testItBootsTheQueueWithoutConnecting(): void
    {
        $ext = CommunicationsModule::boot(self::services(self::GOOD, 'production'));
        self::assertInstanceOf(MessageQueue::class, $ext->messages);
        self::assertSame('communications', CommunicationsModule::name());
        self::assertSame(['security'], CommunicationsModule::after());
    }

    public function testItRefusesMissingOrWeakSecrets(): void
    {
        $bad = [
            'no sealing key id' => array_diff_key(self::GOOD, ['sealing_key_id' => 1]),
            'current key not among secrets' => ['sealing_key_id' => 'k9'] + self::GOOD,
            'no fingerprint key' => ['secrets' => array_diff_key(self::GOOD['secrets'], ['fingerprint' => 1])] + self::GOOD,
            'short sealing secret' => ['secrets' => ['sealing' => ['k1' => 'short']] + self::GOOD['secrets']] + self::GOOD,
            'short fingerprint key' => ['secrets' => ['fingerprint' => 'short'] + self::GOOD['secrets']] + self::GOOD,
            'log transport in production' => ['transports' => ['sms' => ['type' => 'log', 'path' => 'x.log']]] + self::GOOD,
        ];
        foreach ($bad as $why => $config) {
            try {
                CommunicationsModule::boot(self::services($config, 'production'));
                self::fail("booted with {$why}");
            } catch (SiloKitException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private static function services(array $config, string $environment): Services
    {
        return new class ($config, $environment) implements Services {
            public function __construct(private readonly array $config, private readonly string $environment)
            {
            }

            public function clock(): \SiloKit\Contracts\Time\Clock
            {
                return new Clock();
            }

            public function work(): \SiloKit\Contracts\Database\SiloWork
            {
                return new Work(new InMemoryMessageRecords());
            }

            public function authorization(): \SiloKit\Contracts\Policy\Authorization
            {
                return new Authorizer();
            }

            public function environment(): string
            {
                return $this->environment;
            }

            public function config(): array
            {
                return $this->config;
            }

            public function ownSessionAuthorization(): \SiloKit\Contracts\Policy\Authorization { throw new \LogicException('not used'); }
            public function ownSessionAudit(): \SiloKit\Contracts\Audit\AuditWriter { throw new \LogicException('not used'); }
            public function hub(): \PDO { throw new \LogicException('not used'); }
            public function freezes(): \SiloKit\Contracts\Security\FreezeCheck { throw new \LogicException('not used'); }
            public function signals(): \SiloKit\Contracts\Security\SecuritySignals { throw new \LogicException('not used'); }
            public function recoveryPause(): \SiloKit\Contracts\Recovery\RecoveryPause { throw new \LogicException('not used'); }
            public function approvedChanges(): \SiloKit\Contracts\Change\ApprovedChanges { throw new \LogicException('not used'); }
            public function securityMode(): string { throw new \LogicException('not used'); }
            public function connectionFor(\SiloKit\Contracts\Identifier\SiloId $siloId): string { throw new \LogicException('not used'); }
            public function platformSiloId(): \SiloKit\Contracts\Identifier\SiloId { throw new \LogicException('not used'); }
        };
    }
}
