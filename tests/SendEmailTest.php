<?php

namespace Shippinno\Email;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tanigami\ValueObjects\Web\Email;
use Tanigami\ValueObjects\Web\EmailAddress;

class SendEmailTest extends TestCase
{
    /** @test */
    public function testItReattempts()
    {
        $email = new Email(
            'subject',
            'body',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to@example.com')]
        );
        $sendEmail = new FailingSendEmail;
        try {
            $sendEmail->execute($email, 5);
        } catch (EmailNotSentException $e) {
            $this->assertSame(5, $sendEmail->attempts);
        }
    }

    public function testItLogsOnlyClassAndCodeOfCauseWhenGivingUp()
    {
        $email = new Email(
            'SECRET SUBJECT',
            'SECRET BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to@example.com')]
        );
        // SMTP サーバーの応答には宛先アドレスが入りうる
        $cause = new RuntimeException('550 5.1.1 <to@example.com>: Recipient address rejected', 550);
        $logger = new RecordingLogger;
        $sendEmail = new RejectedSendEmail($cause, $logger);
        try {
            $sendEmail->execute($email, 2);
            $this->fail('EmailNotSentException was not thrown.');
        } catch (EmailNotSentException $e) {
            $this->assertSame($cause, $e->getPrevious());
            $this->assertSame([
                ['debug', 'Gave up sending an email after reattempting 2 times.', [
                    'exception_class' => RuntimeException::class,
                    'code' => 550,
                ]],
            ], $logger->records);
        }
    }

    public function testItReturnsZeroWithoutAttemptingIfMaxAttemptsIsLessThanOne()
    {
        $email = new Email(
            'subject',
            'body',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to@example.com')]
        );
        $sendEmail = new FailingSendEmail;

        $this->assertSame(0, $sendEmail->execute($email, 0));
        $this->assertSame(0, $sendEmail->attempts);
    }
}

class FailingSendEmail extends SendEmail
{
    public $attempts = 0;

    protected function doExecute(Email $email, SmtpConfiguration $smtpConfiguration = null): int
    {
        $this->attempts += 1;
        throw new EmailNotSentException;
    }
}

class RejectedSendEmail extends SendEmail
{
    private RuntimeException $cause;

    public function __construct(RuntimeException $cause, RecordingLogger $logger)
    {
        parent::__construct($logger);
        $this->cause = $cause;
    }

    protected function doExecute(Email $email, SmtpConfiguration $smtpConfiguration = null): int
    {
        throw new EmailNotSentException([], $this->cause);
    }
}
