<?php

declare(strict_types=1);

namespace SiloKit\Communications\Transport\WhatsApp;

use SiloKit\Contracts\Communications\TransportFailure;

/**
 * WhatsAppHttp over ext-curl: HTTPS only, certificates verified, no redirects, bounded time. A failure names the
 * curl error number only, never the URL's query, a header or the body.
 *
 * @internal
 */
final class CurlWhatsAppHttp implements WhatsAppHttp
{
    public function __construct(private readonly int $timeoutSeconds = 15)
    {
        if (!\function_exists('curl_init')) {
            throw new \LogicException('The WhatsApp transports need ext-curl.');
        }
    }

    public function post(string $url, array $headers, #[\SensitiveParameter] string $body): array
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \LogicException('A provider is reached over HTTPS only.');
        }
        $h = curl_init($url);
        curl_setopt_array($h, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_map(static fn (string $k, string $v): string => "{$k}: {$v}", array_keys($headers), $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
        ]);
        try {
            $answer = curl_exec($h);
            if (!\is_string($answer)) {
                throw new TransportFailure('No answer from the WhatsApp provider (curl error ' . curl_errno($h) . ').');
            }

            return [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), $answer];
        } finally {
            curl_close($h);
        }
    }
}
