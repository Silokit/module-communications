<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Communications\CommunicationsModule;
use SiloKit\Communications\Transport\LogTransport;
use SiloKit\Communications\Transport\SymfonyMailerTransport;
use SiloKit\Communications\Transport\SymfonyTexterTransport;
use SiloKit\Contracts\Communications\OutboundMessage;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage as MailSent;
use Symfony\Component\Mailer\Transport\TransportInterface as MailTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Notifier\Exception\RuntimeException as TexterException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage as TextSent;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\TransportInterface as TextTransport;

/**
 * Rule communications.transport: what each adapter hands its provider, and that a provider's error
 * never carries the recipient. The providers here are stand-ins: no real provider is tested.
 */
final class TransportsTest extends TestCase
{
    public function testTheMailerAdapterBuildsTheEmailAndReturnsTheProviderId(): void
    {
        $mail = new class () implements MailTransport {
            public ?Email $last = null;
            public bool $fail = false;

            public function send(RawMessage $message, ?Envelope $envelope = null): ?MailSent
            {
                if ($this->fail) {
                    throw new TransportException('550 mailbox thandi@example.co.za unavailable');
                }
                $this->last = $message;
                $sent = new MailSent($message, $envelope ?? Envelope::create($message));
                $sent->setMessageId('provider-123');

                return $sent;
            }

            public function __toString(): string
            {
                return 'stand-in';
            }
        };
        $t = new SymfonyMailerTransport('null://null', 'noreply@shop.example', 'ses', $mail);
        self::assertSame(['email', 'ses'], [$t->channel(), $t->provider()]);
        $id = $t->send(self::message('email', 'thandi@example.co.za', ['subject' => 'Your code', 'text' => 'Code 1', 'html' => '<p>Code 1</p>']));
        self::assertSame('provider-123', $id);
        self::assertSame('thandi@example.co.za', $mail->last->getTo()[0]->getAddress());
        self::assertSame('noreply@shop.example', $mail->last->getFrom()[0]->getAddress());
        self::assertSame(['Your code', 'Code 1', '<p>Code 1</p>'], [$mail->last->getSubject(), $mail->last->getTextBody(), $mail->last->getHtmlBody()]);

        $mail->fail = true;
        try {
            $t->send(self::message('email', 'thandi@example.co.za', ['subject' => 's', 'text' => 't', 'html' => null]));
            self::fail('no failure');
        } catch (TransportFailure $e) {
            self::assertStringNotContainsString('thandi', $e->getMessage());
        }
    }

    public function testTheTexterAdapterSendsTheSmsAndHidesProviderErrors(): void
    {
        $sms = new class () implements TextTransport {
            public ?SmsMessage $last = null;
            public bool $fail = false;

            public function send(MessageInterface $message): ?TextSent
            {
                if ($this->fail) {
                    throw new TexterException('invalid number +27821234589');
                }
                $this->last = $message;
                $sent = new TextSent($message, 'stand-in');
                $sent->setMessageId('SM42');

                return $sent;
            }

            public function supports(MessageInterface $message): bool
            {
                return $message instanceof SmsMessage;
            }

            public function __toString(): string
            {
                return 'stand-in';
            }
        };
        $t = new SymfonyTexterTransport('null://null', 'twilio', $sms);
        self::assertSame('SM42', $t->send(self::message('sms', '+27821234589', ['text' => 'Order ready'])));
        self::assertSame(['+27821234589', 'Order ready'], [$sms->last->getPhone(), $sms->last->getSubject()]);
        $sms->fail = true;
        try {
            $t->send(self::message('sms', '+27821234589', ['text' => 'x']));
            self::fail('no failure');
        } catch (TransportFailure $e) {
            self::assertStringNotContainsString('821234589', $e->getMessage());
        }
    }

    public function testTheLogTransportWritesTheMaskedRecipientAndTheContent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'comms');
        try {
            $t = new LogTransport('sms', $path);
            self::assertSame('log', $t->provider());
            $t->send(self::message('sms', '+27821234589', ['text' => 'Code 482913']));
            $line = (string) file_get_contents($path);
            self::assertStringContainsString('+27*******89', $line);
            self::assertStringContainsString('Code 482913', $line);
            self::assertStringNotContainsString('821234589', $line);
        } finally {
            @unlink($path);
        }
    }

    public function testTheModuleBuildsTransportsAndRefusesTheLogOutsideDevelopment(): void
    {
        $config = ['transports' => ['email' => ['type' => 'mailer', 'from' => 'noreply@shop.example', 'provider' => 'ses'],
            'sms' => ['type' => 'texter', 'provider' => 'twilio']]];
        $secrets = ['dsn' => ['email' => 'null://null', 'sms' => 'null://null']];
        $built = CommunicationsModule::transports($config, $secrets, 'production');
        self::assertSame([['email', 'ses'], ['sms', 'twilio']], array_map(static fn ($t) => [$t->channel(), $t->provider()], $built));

        $log = ['transports' => ['sms' => ['type' => 'log', 'path' => sys_get_temp_dir() . '/comms.log']]];
        self::assertInstanceOf(LogTransport::class, CommunicationsModule::transports($log, [], 'development')[0]);
        foreach ([[$log, [], 'production'], [$log, [], 'staging'], [$config, [], 'production'],
            [['transports' => ['sms' => ['type' => 'mailer', 'from' => 'a@b.example']]], $secrets, 'production'],
            [['transports' => ['push' => ['type' => 'log', 'path' => 'x']]], [], 'development']] as [$c, $s, $env]) {
            try {
                CommunicationsModule::transports($c, $s, $env);
                self::fail('accepted ' . json_encode($c) . " in {$env}");
            } catch (SiloKitException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private static function message(string $channel, string $to, array $content): OutboundMessage
    {
        return new OutboundMessage(Id::generate(IdType::Message), Recipient::of($channel, $to), 'test_purpose', $content);
    }
}
