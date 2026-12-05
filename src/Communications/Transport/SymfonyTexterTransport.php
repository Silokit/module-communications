<?php

declare(strict_types=1);

namespace SiloKit\Communications\Transport;

use SiloKit\Contracts\Communications\MessageTransport;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\TransportFailure;
use Symfony\Component\Notifier\Exception\ExceptionInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport;
use Symfony\Component\Notifier\Transport\TransportInterface;

/**
 * SMS through symfony/notifier: any texter it has a bridge and a DSN for (Twilio, Vonage, Clickatell,
 * …; the bridge package is the adopter's choice). The DSN carries credentials, so it comes from the
 * environment or a vault. A provider error becomes a TransportFailure without the number or the text.
 */
final class SymfonyTexterTransport implements MessageTransport
{
    private ?TransportInterface $transport;

    public function __construct(
        #[\SensitiveParameter] private readonly string $dsn,
        private readonly string $provider = 'texter',
        ?TransportInterface $transport = null,
    ) {
        if (!class_exists(SmsMessage::class)) {
            throw new \LogicException('The SMS transport needs symfony/notifier and a texter bridge.');
        }
        if (preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $provider) !== 1) {
            throw new \InvalidArgumentException('A texter transport has a provider name.');
        }
        $this->transport = $transport;
    }

    public function channel(): string
    {
        return 'sms';
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function send(OutboundMessage $message): ?string
    {
        try {
            $sent = ($this->transport ??= Transport::fromDsn($this->dsn))->send(new SmsMessage($message->recipient->value(), $message->content['text']));
        } catch (ExceptionInterface $e) {
            throw new TransportFailure('The SMS provider refused or failed (' . (new \ReflectionClass($e))->getShortName() . ').');
        } catch (\Throwable $e) {
            throw new TransportFailure('The SMS transport failed (' . (new \ReflectionClass($e))->getShortName() . ').');
        }

        return $sent?->getMessageId();
    }
}
