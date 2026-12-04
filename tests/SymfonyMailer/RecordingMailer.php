<?php

namespace Shippinno\Email\SymfonyMailer;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * send() の呼び出しを記録し、指定した宛先を 1 度だけ SMTP の RCPT TO と同じように拒否する。
 * $failure を渡すと、接続や認証の失敗と同じように毎回それを投げる
 */
class RecordingMailer implements MailerInterface
{
    /** @var array<int, array{message: RawMessage, sender: ?string, recipients: ?string[]}> */
    public array $sent = [];

    /** @var string[] */
    private array $rejectOnce;

    private ?\Throwable $failure;

    public function __construct(array $rejectOnce = [], ?\Throwable $failure = null)
    {
        $this->rejectOnce = $rejectOnce;
        $this->failure = $failure;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $recipients = null === $envelope ? null : array_map(function (Address $address) {
            return $address->getAddress();
        }, $envelope->getRecipients());
        $this->sent[] = [
            'message' => $message,
            'sender' => null === $envelope ? null : $envelope->getSender()->getAddress(),
            'recipients' => $recipients,
        ];
        if (null !== $this->failure) {
            throw $this->failure;
        }
        foreach ($recipients ?? [] as $recipient) {
            $index = array_search($recipient, $this->rejectOnce, true);
            if (false !== $index) {
                unset($this->rejectOnce[$index]);
                throw new TransportException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 Recipient address rejected".', 550);
            }
        }
    }

    /**
     * @return array<int, ?string[]>
     */
    public function envelopes(): array
    {
        return array_column($this->sent, 'recipients');
    }
}
