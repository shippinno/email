<?php
declare(strict_types=1);

namespace Shippinno\Email\SymfonyMailer;

use Psr\Log\LoggerInterface;
use Shippinno\Email\EmailNotSentException;
use Shippinno\Email\SendEmail;
use Shippinno\Email\SmtpConfiguration;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Tanigami\ValueObjects\Web\Email;
use Tanigami\ValueObjects\Web\EmailAddress;
use Throwable;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\EmailValidation;
use ReflectionProperty;
use DateTimeImmutable;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email as MimeEmail;

class SymfonyMailerSendEmail extends SendEmail
{
    /**
     * SMTP サーバーが RCPT TO で宛先を拒否するときの応答コード
     */
    private const RECIPIENT_REJECTION_CODES = [450, 451, 452, 550, 551, 552, 553];

    /**
     * @var MailerInterface
     */
    private $defaultMailer;

    /**
     * @var bool
     */
    private $ignoresSmtpConfiguration;

    /**
     * @param MailerInterface $defaultMailer
     * @param bool $ignoresSmtpConfiguration
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        MailerInterface $defaultMailer,
        bool $ignoresSmtpConfiguration = false,
        LoggerInterface $logger = null
    ) {
        $this->defaultMailer = $defaultMailer;
        $this->ignoresSmtpConfiguration = $ignoresSmtpConfiguration;
        parent::__construct($logger);

        $this->allowInvalidEmailAddresses();
    }

    private function allowInvalidEmailAddresses(): void
    {
        $reflection = new ReflectionProperty(Address::class, 'validator');
        $reflection->setValue(null, new class extends EmailValidator {
            public function isValid(string $email, EmailValidation $emailValidation): bool
            {
                // v1 の NonRFCEmailValidator と同じ規則。キャリアメールなど RFC 非準拠のアドレスは通し、明らかに不正なものは拒否する
                return substr_count($email, '@') >= 1 && preg_match('/^.+\@\S+\.\S+$/', $email) === 1;
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    protected function doExecute(Email $email, ?SmtpConfiguration $smtpConfiguration = null, ?array $recipients = null): int
    {
        $message = (new MimeEmail)
            ->subject($email->subject())
            ->from($email->from()->emailAddress())
            ->text($email->body())
            ->to(...array_map(function (EmailAddress $emailAddress) {
                return $emailAddress->emailAddress();
            }, $email->tos()))
            ->cc(...array_map(function (EmailAddress $emailAddress) {
                return $emailAddress->emailAddress();
            }, $email->ccs()))
            ->bcc(...array_map(function (EmailAddress $emailAddress) {
                return $emailAddress->emailAddress();
            }, $email->bccs()));
        foreach ($email->attachments() as $attachment) {
            $message->attach($attachment->content(), $attachment->fileName(), $attachment->mimeType());
        }

        if (false === $this->ignoresSmtpConfiguration && null !== $smtpConfiguration) {
            $recipientCount = $this->sendToEachRecipient(
                $this->smtpConfiguredMailer($smtpConfiguration),
                $message,
                new Address($email->from()->emailAddress()),
                $recipients ?? $this->recipientsOf($email)
            );
        } else {
            try {
                $this->defaultMailer->send($message);
            } catch (Throwable $e) {
                throw new EmailNotSentException([], $e);
            }
            $recipientCount = $this->countRecipientsOfEmail($email);
        }

        // 宛先・件名・本文は個人情報を含みうるので、ログには件数だけを残す
        $this->logger->debug('An email was successfully sent.', [
            'recipient_count' => $recipientCount,
        ]);

        return $recipientCount;
    }

    /**
     * SMTP では 1 件の宛先が RCPT TO で拒否されると Symfony Mailer は全員への送信を中断するので、宛先ごとに封筒を分けて送る。
     * ヘッダー（To・Cc）は元のメールのまま。
     *
     * @param MailerInterface $mailer
     * @param MimeEmail $message
     * @param Address $sender
     * @param string[] $recipients
     * @return int
     * @throws EmailNotSentException 送れなかった宛先を recipients() に入れる
     */
    private function sendToEachRecipient(MailerInterface $mailer, MimeEmail $message, Address $sender, array $recipients): int
    {
        try {
            $message->ensureValidity();
        } catch (Throwable $e) {
            throw new EmailNotSentException([], $e);
        }
        // 宛先ごとに Message-ID と Date が変わらないよう、先に決めておく
        $message->getHeaders()->addIdHeader('Message-ID', $message->generateMessageId());
        $message->date(new DateTimeImmutable);

        $failedRecipients = [];
        $lastError = null;
        foreach ($recipients as $index => $recipient) {
            try {
                $mailer->send($message, new Envelope($sender, [new Address($recipient)]));
            } catch (TransportExceptionInterface $e) {
                // RCPT TO の拒否と確実に分かるときだけ、その宛先だけの失敗として次の宛先に進む。
                // それ以外（接続直後の拒否、421、MAIL FROM や本文の拒否など）は残りの宛先でも同じなので、下と同じく打ち切る。
                // 見分けられないときも打ち切る側に倒れるので、宛先の数だけ同じ失敗を繰り返すことはない
                $lastError = $e;
                if ($this->isRecipientRejection($e)) {
                    $failedRecipients[] = $recipient;
                    continue;
                }
                $failedRecipients = array_merge($failedRecipients, array_slice($recipients, $index));
                break;
            } catch (Throwable $e) {
                // 接続や認証の失敗は残りの宛先でも同じなので、宛先の数だけ接続し直さずに残りをすべて失敗にする
                $lastError = $e;
                $failedRecipients = array_merge($failedRecipients, array_slice($recipients, $index));
                break;
            }
        }
        if (count($failedRecipients) > 0) {
            throw new EmailNotSentException($failedRecipients, $lastError);
        }

        return count($recipients);
    }

    /**
     * Symfony の SmtpTransport は、RCPT TO の応答が想定外のとき
     * 'Expected response code "250/251/252" but got code "<code>"' という例外を投げる（7.4 で確認）。
     * MAIL FROM（250）、DATA（354）、本文の送信（250）は期待するコードが違うので、これで RCPT TO と見分ける。
     * Symfony が文言を変えたら一致しなくなり、打ち切る側（1 件の拒否で残りにも届かない）に倒れる
     */
    private function isRecipientRejection(TransportExceptionInterface $e): bool
    {
        return in_array($e->getCode(), self::RECIPIENT_REJECTION_CODES, true)
            && str_starts_with($e->getMessage(), 'Expected response code "250/251/252" ');
    }

    /**
     * @param Email $email
     * @return int
     */
    protected function countRecipientsOfEmail(Email $email): int
    {
        return count($email->tos()) + count($email->ccs()) + count($email->bccs());
    }

    /**
     * @param SmtpConfiguration $smtpConfiguration
     * @return MailerInterface
     */
    protected function smtpConfiguredMailer(SmtpConfiguration $smtpConfiguration): MailerInterface
    {
        return new Mailer(
            (new EsmtpTransport($smtpConfiguration->host(), $smtpConfiguration->port()))
                ->setUsername($smtpConfiguration->username())
                ->setPassword($smtpConfiguration->password())
        );
    }
}
