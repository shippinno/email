<?php
declare(strict_types=1);

namespace Shippinno\Email;

use Exception;
use Throwable;

class EmailNotSentException extends Exception
{
    /**
     * @var array
     */
    private $recipients;

    /**
     * @param array|null $recipients
     * @param Throwable|null $previous
     */
    public function __construct(?array $recipients = [], Throwable $previous = null)
    {
        $this->recipients = is_null($recipients) ? [] : $recipients;
        $message = 'Failed to send email.';
        if (count($this->recipients) > 0) {
            $message .= ' Recipients: ' . implode(', ', $this->recipients());
        }
        parent::__construct($message, 0, $previous);
    }

    /**
     * @return string[]
     */
    public function recipients(): array
    {
        return $this->recipients;
    }
}
