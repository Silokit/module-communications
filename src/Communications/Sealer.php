<?php

declare(strict_types=1);

namespace SiloKit\Communications;

use SiloKit\Contracts\Communications\CommunicationRules;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Identifier\SiloId;

/**
 * Rule communications.sealing: recipient and content sealed together with XChaCha20-Poly1305 under the
 * Silo's key (HKDF from a vault secret), bound to the message's own fields. Secrets are listed by key
 * id: the current one seals, earlier ones still open messages queued before a rotation. A message whose
 * key is gone, or whose sealed part or fields were changed, does not open.
 *
 * @internal
 */
final class Sealer
{
    /** @param array<string, string> $secrets key_id => secret (at least 32 bytes) */
    public function __construct(#[\SensitiveParameter] private readonly array $secrets, private readonly string $currentKeyId)
    {
        if (!isset($secrets[$currentKeyId])) {
            throw new \InvalidArgumentException('The current sealing key is not among the sealing secrets.');
        }
        foreach ($secrets as $id => $secret) {
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', (string) $id) !== 1 || \strlen($secret) < 32) {
                throw new \InvalidArgumentException('A sealing key id is 1–32 lowercase characters and its secret at least 32 bytes.');
            }
        }
    }

    public function keyId(): string
    {
        return $this->currentKeyId;
    }

    /**
     * @param array<string, mixed> $message with message_id, silo_id, channel, purpose, expires_at, key_id
     * @param array<string, mixed> $content
     * @return string nonce || ciphertext
     */
    public function seal(array $message, Recipient $recipient, #[\SensitiveParameter] array $content): string
    {
        $key = CommunicationRules::sealKey($this->secrets[$message['key_id']] ?? throw new \LogicException('Unknown sealing key.'), SiloId::of($message['silo_id']));
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plain = json_encode(['recipient' => $recipient->value(), 'content' => $content], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, CommunicationRules::associatedData($message), $nonce, $key);
        } finally {
            sodium_memzero($plain);
            sodium_memzero($key);
        }
    }

    /**
     * @param array<string, mixed> $message the stored row
     * @return array{0: Recipient, 1: array<string, mixed>}|null null when it cannot be opened
     */
    public function open(array $message, string $sealed): ?array
    {
        $secret = $this->secrets[$message['key_id']] ?? null;
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($secret === null || \strlen($sealed) <= $n) {
            return null;
        }
        $key = CommunicationRules::sealKey($secret, SiloId::of($message['silo_id']));
        try {
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($sealed, $n), CommunicationRules::associatedData($message), substr($sealed, 0, $n), $key);
        } catch (\SodiumException) {
            $plain = false;
        } finally {
            sodium_memzero($key);
        }
        if ($plain === false) {
            return null;
        }
        $data = json_decode($plain, true);
        sodium_memzero($plain);
        if (!\is_array($data) || !\is_string($data['recipient'] ?? null) || !\is_array($data['content'] ?? null)) {
            return null;
        }
        try {
            return [Recipient::of($message['channel'], $data['recipient']), $data['content']];
        } catch (\Throwable) {
            return null;
        }
    }
}
