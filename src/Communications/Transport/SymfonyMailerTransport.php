<?php

declare(strict_types=1);

namespace SiloKit\Communications\Transport;

use SiloKit\Contracts\Communications\MessageTransport;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\TransportFailure;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Email through symfony/mailer: any provider it has a DSN for (SMTP, SES, Mailgun, Postmark, …). The
 * DSN carries credentials, so it comes from the environment or a vault, never silokit.yaml. A provider
 * error becomes a TransportFailure whose text never carries the recipient or the content.
 */
final class SymfonyMailerTransport implements MessageTransport
{
    private ?TransportInterface $transport;

    public function __construct(
        #[\SensitiveParameter] private readonly string $dsn,
        private readonly string $from,
        private readonly string $provider = 'mailer',
        ?TransportInterface $transport = null,
    ) {
        if (!class_exists(Email::class)) {
            throw new \LogicException('The mailer transport needs symfony/mailer.');
        }
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false || preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $provider) !== 1) {
            throw new \InvalidArgumentException('A mailer transport has a from address and a provider name.');
        }
        $this->transport = $transport;
    }

    public function channel(): string
    {
        return 'email';
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function send(OutboundMessage $message): ?string
    {
        $email = (new Email())->from(new Address($this->from))->to($message->recipient->value())
            ->subject($message->content['subject'])->text($message->content['text']);
        if (($message->content['html'] ?? null) !== null) {
            $email->html($message->content['html']);
        }
        $email->getHeaders()->addTextHeader('X-SiloKit-Message', $message->messageId->value);
        try {
            $sent = ($this->transport ??= Transport::fromDsn($this->dsn))->send($email);
        } catch (TransportExceptionInterface $e) {
            throw new TransportFailure('The mail provider refused or failed (' . (new \ReflectionClass($e))->getShortName() . ').');
        } catch (\Throwable $e) {
            throw new TransportFailure('The mail transport failed (' . (new \ReflectionClass($e))->getShortName() . ').');
        }

        return $sent?->getMessageId();
    }
}
