<?php

namespace Shippinno\Email\SymfonyMailer;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * send() の呼び出しを記録し、指定した宛先を 1 度だけ SMTP の RCPT TO と同じように拒否する。
 * $unreachable なら、接続できないときと同じように毎回失敗する
 */
class RecordingMailer implements MailerInterface
{
    /** @var array<int, array{message: RawMessage, sender: ?string, recipients: ?string[]}> */
    public array $sent = [];

    /** @var string[] */
    private array $rejectOnce;

    private bool $unreachable;

    public function __construct(array $rejectOnce = [], bool $unreachable = false)
    {
        $this->rejectOnce = $rejectOnce;
        $this->unreachable = $unreachable;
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
        if ($this->unreachable) {
            throw new TransportException('Connection could not be established with host "smtp.example.com".');
        }
        foreach ($recipients ?? [] as $recipient) {
            $index = array_search($recipient, $this->rejectOnce, true);
            if (false !== $index) {
                unset($this->rejectOnce[$index]);
                throw new UnexpectedResponseException('Expected response code "250/251/252" but got code "550".', 550);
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
