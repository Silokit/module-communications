<?php

declare(strict_types=1);

namespace SiloKit\Communications\Transport\WhatsApp;

use SiloKit\Contracts\Communications\TransportFailure;

/**
 * The one HTTP call a WhatsApp adapter makes: a POST to the provider. CurlWhatsAppHttp is the implementation;
 * tests script it.
 *
 * @internal
 */
interface WhatsAppHttp
{
    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string} the status and body of the provider's answer
     * @throws TransportFailure when no answer came (the worker retries)
     */
    public function post(string $url, array $headers, #[\SensitiveParameter] string $body): array;
}
