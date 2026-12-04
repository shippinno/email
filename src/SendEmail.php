<?php
declare(strict_types=1);

namespace Shippinno\Email;

use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tanigami\ValueObjects\Web\Email;
use Tanigami\ValueObjects\Web\EmailAddress;
use Throwable;

abstract class SendEmail
{
    use LoggerAwareTrait;

    /**
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        LoggerInterface $logger = null
    ) {
        $this->setLogger(is_null($logger) ? new NullLogger : $logger);
    }

    /**
     * @param Email $email
     * @param int $maxAttempts
     * @param SmtpConfiguration|null $smtpConfiguration
     * @return int
     * @throws EmailNotSentException
     * @throws Throwable
     */
    public function execute(Email $email, int $maxAttempts = 1, SmtpConfiguration $smtpConfiguration = null): int
    {
        // null は全員に送る。宛先ごとに送る実装が一部の宛先だけ失敗したら、次の回はその宛先だけに送り直す
        $recipients = null;
        $delivered = 0;
        for ($i = 1; $i <= $maxAttempts; $i++) {
            try {
                return $delivered + $this->doExecute($email, $smtpConfiguration, $recipients);
            } catch (EmailNotSentException|Throwable $e) {
                if ($e instanceof EmailNotSentException && count($e->recipients()) > 0) {
                    $delivered += count($recipients ?? $this->recipientsOf($email)) - count($e->recipients());
                    $recipients = $e->recipients();
                }
                if ($i < $maxAttempts) {
                    continue;
                }
                // 例外のメッセージには SMTP サーバーの応答（宛先アドレスを含みうる）が入るので、クラスとコードだけを残す。
                // 例外そのものは呼び出し側に投げ直す
                $cause = $e->getPrevious() ?? $e;
                $this->logger->debug(sprintf('Gave up sending an email after reattempting %d times.', $i), [
                    'exception_class' => get_class($cause),
                    'code' => $cause->getCode(),
                ]);
                throw $e;
            }
        }

        return 0;
    }

    /**
     * @param Email $email
     * @return string[] To・Cc・Bcc の宛先。重複は除く
     */
    protected function recipientsOf(Email $email): array
    {
        return array_values(array_unique(array_map(function (EmailAddress $emailAddress) {
            return $emailAddress->emailAddress();
        }, array_merge($email->tos(), $email->ccs(), $email->bccs()))));
    }

    /**
     * @param Email $email
     * @param SmtpConfiguration|null $smtpConfiguration
     * @param string[]|null $recipients 送る宛先。null なら全員。宛先ごとに送らない実装は無視してよい
     * @return int 送れた宛先の数
     * @throws EmailNotSentException 一部の宛先だけ失敗したときは、その宛先を recipients() に入れる
     */
    abstract protected function doExecute(Email $email, ?SmtpConfiguration $smtpConfiguration = null, ?array $recipients = null): int;
}
