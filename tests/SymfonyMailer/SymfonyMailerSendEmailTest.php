<?php

namespace Shippinno\Email\SymfonyMailer;

use Exception;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Shippinno\Email\EmailNotSentException;
use Shippinno\Email\RecordingLogger;
use Shippinno\Email\SmtpConfiguration;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Tanigami\ValueObjects\Web\Email;
use Tanigami\ValueObjects\Web\EmailAddress;
use Tanigami\ValueObjects\Web\EmailAttachment;

class SymfonyMailerSendEmailTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @test */
    public function testSendFullEmail()
    {
        /*
         * テストをする場合、 mock が final クラスをモックできないため、Mailer クラスの final を一時的に取って実行すること。
         */

        $email = new Email(
            'SUBJECT',
            'BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to1@example.com'), new EmailAddress('to2@example.com')],
            [new EmailAddress('cc1@example.com'), new EmailAddress('cc2@example.com')],
            [new EmailAddress('bcc1@example.com'), new EmailAddress('bcc2@example.com')],
            [new EmailAttachment('c,s,v,1', 'file.csv'), new EmailAttachment('<p>Hello</p>', 'file.html')]
        );

        $mailer = Mockery::mock(MailerInterface::class);
        $mailer
            ->shouldReceive('send')
            ->withArgs(function (MimeEmail $message) {
                $subject = $message->getSubject();
                $body = $message->getTextBody();
                $from = $message->getFrom();
                $to = $message->getTo();
                $cc = $message->getCc();
                $bcc = $message->getBcc();
                $attachments = $message->getAttachments();

                return
                    $subject === 'SUBJECT'
                    && $body === 'BODY'
                    && $from == [Address::create('from@example.com')]
                    && $to == [Address::create('to1@example.com'), Address::create('to2@example.com')]
                    && $cc == [Address::create('cc1@example.com'), Address::create('cc2@example.com')]
                    && $bcc == [Address::create('bcc1@example.com'), Address::create('bcc2@example.com')]
                    && $attachments[0]->getBody() === 'c,s,v,1'
                    && $attachments[1]->getBody() === '<p>Hello</p>';
            })
            ->once()
            ->andReturn(count(array_merge($email->tos(), $email->ccs(), $email->bccs())));
        $sendEmail = new SymfonyMailerSendEmail($mailer);
        $sendEmail->execute($email);
    }

    /** @test */
    public function testItThrowsExceptionIfErrorOccurs()
    {
        $this->expectException(\Shippinno\Email\EmailNotSentException::class);
        $email = new Email(
            'SUBJECT',
            'BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to@example.com')]
        );
        $mailer = Mockery::mock(MailerInterface::class);
        $mailer
            ->shouldReceive('send')
            ->once()
            ->andThrow(new Exception);
        $sendEmail = new SymfonyMailerSendEmail($mailer);
        $sendEmail->execute($email);
    }

    public function testItThrowsExceptionWithoutRecipientsAndWithCauseIfSendingFails()
    {
        $email = new Email(
            'SUBJECT',
            'BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to@example.com')]
        );
        $cause = new Exception('Connection could not be established');
        $mailer = Mockery::mock(MailerInterface::class);
        $mailer
            ->shouldReceive('send')
            ->once()
            ->andThrow($cause);
        $sendEmail = new SymfonyMailerSendEmail($mailer);
        try {
            $sendEmail->execute($email);
            $this->fail('EmailNotSentException was not thrown.');
        } catch (EmailNotSentException $e) {
            $this->assertSame([], $e->recipients());
            $this->assertSame('Failed to send email.', $e->getMessage());
            $this->assertSame($cause, $e->getPrevious());
        }
    }

    public function testItReturnsNumberOfRecipientsIfSent()
    {
        $email = new Email(
            'SUBJECT',
            'BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to1@example.com'), new EmailAddress('to2@example.com')],
            [new EmailAddress('cc@example.com')],
            [new EmailAddress('bcc@example.com')]
        );
        $mailer = Mockery::mock(MailerInterface::class);
        $mailer->shouldReceive('send')->once();
        $sendEmail = new SymfonyMailerSendEmail($mailer);

        $this->assertSame(4, $sendEmail->execute($email));
    }

    public function testItLogsOnlyNumberOfRecipientsIfSent()
    {
        $email = new Email(
            'SECRET SUBJECT',
            'SECRET BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to@example.com')],
            [new EmailAddress('cc@example.com')]
        );
        $mailer = Mockery::mock(MailerInterface::class);
        $mailer->shouldReceive('send')->once();
        $logger = new RecordingLogger;
        $sendEmail = new SymfonyMailerSendEmail($mailer, false, $logger);

        $sendEmail->execute($email);

        $this->assertSame([
            ['debug', 'An email was successfully sent.', ['recipient_count' => 2]],
        ], $logger->records);
    }

    public function testItSendsOnceToAllRecipientsThroughDefaultMailer()
    {
        $defaultMailer = new RecordingMailer;
        $smtpMailer = new RecordingMailer;
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp($defaultMailer, $smtpMailer);

        $this->assertSame(4, $sendEmail->execute($this->emailToFourRecipients()));
        $this->assertSame([null], $defaultMailer->envelopes());
        $this->assertSame([], $smtpMailer->sent);
    }

    public function testItSendsOnceToAllRecipientsThroughDefaultMailerIfSmtpConfigurationIsIgnored()
    {
        $defaultMailer = new RecordingMailer;
        $smtpMailer = new RecordingMailer;
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp($defaultMailer, $smtpMailer, true);

        $this->assertSame(4, $sendEmail->execute($this->emailToFourRecipients(), 1, $this->smtpConfiguration()));
        $this->assertSame([null], $defaultMailer->envelopes());
        $this->assertSame([], $smtpMailer->sent);
    }

    public function testItSendsToEachRecipientSeparatelyThroughSmtpConfiguration()
    {
        $defaultMailer = new RecordingMailer;
        $smtpMailer = new RecordingMailer;
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp($defaultMailer, $smtpMailer);

        $this->assertSame(4, $sendEmail->execute($this->emailToFourRecipients(), 1, $this->smtpConfiguration()));
        $this->assertSame([], $defaultMailer->sent);
        $this->assertSame([['to1@example.com'], ['to2@example.com'], ['cc@example.com'], ['bcc@example.com']], $smtpMailer->envelopes());
        foreach ($smtpMailer->sent as $sent) {
            $this->assertSame('from@example.com', $sent['sender']);
            // ヘッダーは宛先ごとに変えず、元のメールのまま
            $this->assertEquals([new Address('to1@example.com'), new Address('to2@example.com')], $sent['message']->getTo());
            $this->assertEquals([new Address('cc@example.com')], $sent['message']->getCc());
        }
    }

    public function testItDeliversToOthersAndReportsRejectedRecipientThroughSmtpConfiguration()
    {
        $smtpMailer = new RecordingMailer(['to2@example.com']);
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp(new RecordingMailer, $smtpMailer);
        try {
            $sendEmail->execute($this->emailToFourRecipients(), 1, $this->smtpConfiguration());
            $this->fail('EmailNotSentException was not thrown.');
        } catch (EmailNotSentException $e) {
            $this->assertSame(['to2@example.com'], $e->recipients());
            $this->assertInstanceOf(TransportException::class, $e->getPrevious());
            $this->assertSame([['to1@example.com'], ['to2@example.com'], ['cc@example.com'], ['bcc@example.com']], $smtpMailer->envelopes());
        }
    }

    public function testItResendsOnlyToRejectedRecipientThroughSmtpConfiguration()
    {
        $smtpMailer = new RecordingMailer(['to2@example.com']);
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp(new RecordingMailer, $smtpMailer);

        $this->assertSame(4, $sendEmail->execute($this->emailToFourRecipients(), 2, $this->smtpConfiguration()));
        $this->assertSame(
            [['to1@example.com'], ['to2@example.com'], ['cc@example.com'], ['bcc@example.com'], ['to2@example.com']],
            $smtpMailer->envelopes()
        );
    }

    /**
     * @dataProvider failuresNotSpecificToRecipient
     */
    public function testItStopsSendingToRemainingRecipientsIfFailureIsNotSpecificToRecipient(\Throwable $failure)
    {
        $smtpMailer = new RecordingMailer([], $failure);
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp(new RecordingMailer, $smtpMailer);
        try {
            $sendEmail->execute($this->emailToFourRecipients(), 1, $this->smtpConfiguration());
            $this->fail('EmailNotSentException was not thrown.');
        } catch (EmailNotSentException $e) {
            // 接続や認証の失敗で宛先の数だけ接続し直さない
            $this->assertCount(1, $smtpMailer->sent);
            $this->assertSame(['to1@example.com', 'to2@example.com', 'cc@example.com', 'bcc@example.com'], $e->recipients());
        }
    }

    public static function failuresNotSpecificToRecipient(): array
    {
        return [
            'unreachable' => [new TransportException('Connection could not be established with host "smtp.example.com".')],
            'authentication failed' => [new TransportException('Failed to authenticate on SMTP server.', 535)],
            'greeting rejected' => [new TransportException('Expected response code "220" but got code "554".', 554)],
            'closing channel' => [new TransportException('Expected response code "250/251/252" but got code "421".', 421)],
            // 550 や 552 は RCPT TO 以外（MAIL FROM、本文の送信）でも返る
            'sender rejected' => [new TransportException('Expected response code "250" but got code "550", with message "550 5.7.1 Sender rejected".', 550)],
            'message too large' => [new TransportException('Expected response code "250" but got code "552", with message "552 5.3.4 Message too big".', 552)],
            'data rejected' => [new TransportException('Expected response code "354" but got code "554".', 554)],
        ];
    }

    public function testItTreatsRcptToRejectionAsRecipientSpecific()
    {
        // RCPT TO の拒否は、期待するコードが 250/251/252 の TransportException になる（UnexpectedResponseException がない Symfony でも同じ）
        $smtpMailer = new class implements MailerInterface {
            public array $recipients = [];

            public function send(\Symfony\Component\Mime\RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                $recipient = $envelope->getRecipients()[0]->getAddress();
                $this->recipients[] = $recipient;
                if ('to2@example.com' === $recipient) {
                    throw new TransportException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 Recipient address rejected".', 550);
                }
            }
        };
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp(new RecordingMailer, $smtpMailer);
        try {
            $sendEmail->execute($this->emailToFourRecipients(), 1, $this->smtpConfiguration());
            $this->fail('EmailNotSentException was not thrown.');
        } catch (EmailNotSentException $e) {
            $this->assertSame(['to2@example.com'], $e->recipients());
            $this->assertSame(['to1@example.com', 'to2@example.com', 'cc@example.com', 'bcc@example.com'], $smtpMailer->recipients);
        }
    }

    public function testItSendsOnlyOnceToDuplicateRecipientThroughSmtpConfiguration()
    {
        $smtpMailer = new RecordingMailer;
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp(new RecordingMailer, $smtpMailer);
        $email = new Email(
            'SUBJECT',
            'BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to@example.com')],
            [],
            [new EmailAddress('to@example.com'), new EmailAddress('bcc@example.com')]
        );

        $this->assertSame(2, $sendEmail->execute($email, 1, $this->smtpConfiguration()));
        $this->assertSame([['to@example.com'], ['bcc@example.com']], $smtpMailer->envelopes());
    }

    public function testItSendsSameMessageIdToEachRecipientThroughSmtpConfiguration()
    {
        $smtpMailer = new RecordingMailer;
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp(new RecordingMailer, $smtpMailer);

        $sendEmail->execute($this->emailToFourRecipients(), 1, $this->smtpConfiguration());

        $messageIds = array_map(function (array $sent) {
            return $sent['message']->getPreparedHeaders()->get('Message-ID')->getBodyAsString();
        }, $smtpMailer->sent);
        $this->assertCount(4, $messageIds);
        $this->assertCount(1, array_unique($messageIds));
    }

    public function testItThrowsExceptionWithoutSendingIfEmailHasNoRecipientsThroughSmtpConfiguration()
    {
        $smtpMailer = new RecordingMailer;
        $sendEmail = new SymfonyMailerSendEmailWithFakeSmtp(new RecordingMailer, $smtpMailer);
        try {
            $sendEmail->execute(
                new Email('SUBJECT', 'BODY', new EmailAddress('from@example.com'), []),
                1,
                $this->smtpConfiguration()
            );
            $this->fail('EmailNotSentException was not thrown.');
        } catch (EmailNotSentException $e) {
            $this->assertSame([], $e->recipients());
            $this->assertSame([], $smtpMailer->sent);
        }
    }

    private function emailToFourRecipients(): Email
    {
        return new Email(
            'SUBJECT',
            'BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to1@example.com'), new EmailAddress('to2@example.com')],
            [new EmailAddress('cc@example.com')],
            [new EmailAddress('bcc@example.com')]
        );
    }

    private function smtpConfiguration(): SmtpConfiguration
    {
        return new SmtpConfiguration('smtp.example.com', 587, 'username', 'password');
    }

    /** @test */
    public function testItCreatesSmtpConfiguredMailer()
    {
        $mailer = Mockery::mock(MailerInterface::class);
        $sendEmail = new SymfonyMailerSendEmail($mailer, false);
        $class = new ReflectionClass(get_class($sendEmail));
        $method = $class->getMethod('smtpConfiguredMailer');
        $method->setAccessible(true);
        $mailer = $method->invokeArgs(
            $sendEmail,
            [new SmtpConfiguration('host.com', 123, 'username', 'password')]
        );

        $oReflectionClass = new ReflectionClass($mailer);
        $property = $oReflectionClass->getProperty('transport');
        $property->setAccessible(true);
        /** @var EsmtpTransport $transport */
        $transport = $property->getValue($mailer);

        $this->assertSame('host.com', $transport->getStream()->getHost());
        $this->assertSame(123, $transport->getStream()->getPort());
        $this->assertSame('username', $transport->getUsername());
        $this->assertSame('password', $transport->getPassword());
    }

    /** @test */
    public function testAllowingNonRFCEmailAddress()
    {
        // Trigger the bypass by instantiating the class
        new SymfonyMailerSendEmail(Mockery::mock(MailerInterface::class)); 

        $message = new MimeEmail;
        $message->to('email..@docomo.ne.jp');
        $this->assertTrue(true);
    }

    /**
     * @dataProvider totallyWrongEmailAddresses
     */
    public function testItStillDisallowsTotallyWrongEmailAddress(string $address)
    {
        new SymfonyMailerSendEmail(Mockery::mock(MailerInterface::class));

        $this->expectException(RfcComplianceException::class);
        new Address($address);
    }

    public static function totallyWrongEmailAddresses(): array
    {
        return [
            'no at sign' => ['ThisIsNotEmailAddressAtAll'],
            'no dot in domain' => ['ThisIsNot@EmailAddress@AtAll'],
        ];
    }
}

/**
 * SmtpConfiguration から作る Mailer を差し替える
 */
class SymfonyMailerSendEmailWithFakeSmtp extends SymfonyMailerSendEmail
{
    private MailerInterface $smtpMailer;

    public function __construct(MailerInterface $defaultMailer, MailerInterface $smtpMailer, bool $ignoresSmtpConfiguration = false)
    {
        parent::__construct($defaultMailer, $ignoresSmtpConfiguration);
        $this->smtpMailer = $smtpMailer;
    }

    protected function smtpConfiguredMailer(SmtpConfiguration $smtpConfiguration): MailerInterface
    {
        return $this->smtpMailer;
    }
}
