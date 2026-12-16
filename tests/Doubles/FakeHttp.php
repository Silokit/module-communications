<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Doubles;

use SiloKit\Communications\Transport\WhatsApp\WhatsAppHttp;

/** Answers each POST with the next scripted answer and remembers the request. */
final class FakeHttp implements WhatsAppHttp
{
    /** @var list<array{url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];
    /** @var list<array{0: int, 1: string}> */
    public array $answers = [];

    public function post(string $url, array $headers, string $body): array
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

        return array_shift($this->answers) ?? throw new \LogicException('No answer scripted.');
    }
}
