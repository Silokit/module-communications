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
     * A message addressed to a PERSON (D62) is sealed with the PERSON's id in place of the recipient: its phone is
     * never sealed, and a record whose PERSON was changed no longer opens.
     *
     * @param array<string, mixed> $message with message_id, silo_id, channel, purpose, expires_at, key_id (and recipient_person_id)
     * @param Recipient|null $recipient null when the message is addressed to the PERSON in $message['recipient_person_id']
     * @param array<string, mixed> $content
     * @return string nonce || ciphertext
     */
    public function seal(array $message, ?Recipient $recipient, #[\SensitiveParameter] array $content): string
    {
        $person = $message['recipient_person_id'] ?? null;
        if (($recipient === null) === ($person === null)) {
            throw new \LogicException('A message is sealed with its recipient or its PERSON, one of them.');
        }
        $key = CommunicationRules::sealKey($this->secrets[$message['key_id']] ?? throw new \LogicException('Unknown sealing key.'), SiloId::of($message['silo_id']));
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plain = json_encode($recipient === null ? ['recipient_person_id' => $person, 'content' => $content] : ['recipient' => $recipient->value(), 'content' => $content],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, CommunicationRules::associatedData($message), $nonce, $key);
        } finally {
            sodium_memzero($plain);
            sodium_memzero($key);
        }
    }

    /**
     * @param array<string, mixed> $message the stored row
     * @return array{0: ?Recipient, 1: array<string, mixed>}|null null when it cannot be opened; the recipient is null
     *         when the message is addressed to its PERSON (found again at delivery)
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
        if (!\is_array($data) || !\is_array($data['content'] ?? null)) {
            return null;
        }
        $person = $message['recipient_person_id'] ?? null;
        if (\array_key_exists('recipient_person_id', $data)) {
            // Sealed for a PERSON: it opens only on the record of that same PERSON.
            return \is_string($person) && $data['recipient_person_id'] === $person && !\array_key_exists('recipient', $data) ? [null, $data['content']] : null;
        }
        if ($person !== null || !\is_string($data['recipient'] ?? null)) {
            return null;
        }
        try {
            return [Recipient::of($message['channel'], $data['recipient']), $data['content']];
        } catch (\Throwable) {
            return null;
        }
    }
}
