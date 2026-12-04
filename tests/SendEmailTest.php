<?php

namespace Shippinno\Email;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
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

    public function testItLogsOnlyCauseWhenGivingUp()
    {
        $email = new Email(
            'SECRET SUBJECT',
            'SECRET BODY',
            new EmailAddress('from@example.com'),
            [new EmailAddress('to@example.com')]
        );
        $logger = new GiveUpRecordingLogger;
        $sendEmail = new FailingSendEmail($logger);
        try {
            $sendEmail->execute($email, 2);
            $this->fail('EmailNotSentException was not thrown.');
        } catch (EmailNotSentException $e) {
            $this->assertSame([
                ['debug', 'Gave up sending an email after reattempting 2 times.', ['exception' => $e]],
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

class GiveUpRecordingLogger extends AbstractLogger
{
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}
