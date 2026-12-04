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

    public function testItRetriesWholeEmailIfFailedRecipientsAreUnknown()
    {
        $email = new Email(
            'subject',
            'body',
            new EmailAddress('from@example.com'),
            [new EmailAddress('a@example.com'), new EmailAddress('b@example.com')]
        );
        $sendEmail = new FailingSendEmail;
        try {
            $sendEmail->execute($email, 3);
            $this->fail('EmailNotSentException was not thrown.');
        } catch (EmailNotSentException $e) {
            $this->assertSame([null, null, null], $sendEmail->recipientsOfAttempts);
        }
    }

    public function testItResendsOnlyToRejectedRecipientsAndReturnsTotal()
    {
        $email = new Email(
            'subject',
            'body',
            new EmailAddress('from@example.com'),
            [new EmailAddress('a@example.com'), new EmailAddress('b@example.com')],
            [new EmailAddress('c@example.com')]
        );
        $sendEmail = new PartiallyRejectingSendEmail(['b@example.com']);

        $this->assertSame(3, $sendEmail->execute($email, 2));
        $this->assertSame([null, ['b@example.com']], $sendEmail->recipientsOfAttempts);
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

    public array $recipientsOfAttempts = [];

    protected function doExecute(Email $email, ?SmtpConfiguration $smtpConfiguration = null, ?array $recipients = null): int
    {
        $this->attempts += 1;
        $this->recipientsOfAttempts[] = $recipients;
        throw new EmailNotSentException;
    }
}

/**
 * 1 回目は指定した宛先だけ拒否し、2 回目以降は渡された宛先すべてに送れたことにする
 */
class PartiallyRejectingSendEmail extends SendEmail
{
    public array $recipientsOfAttempts = [];

    private array $rejected;

    public function __construct(array $rejected)
    {
        parent::__construct();
        $this->rejected = $rejected;
    }

    protected function doExecute(Email $email, ?SmtpConfiguration $smtpConfiguration = null, ?array $recipients = null): int
    {
        $this->recipientsOfAttempts[] = $recipients;
        if (count($this->recipientsOfAttempts) === 1) {
            throw new EmailNotSentException($this->rejected);
        }

        return count($recipients);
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

    protected function doExecute(Email $email, ?SmtpConfiguration $smtpConfiguration = null, ?array $recipients = null): int
    {
        throw new EmailNotSentException([], $this->cause);
    }
}
