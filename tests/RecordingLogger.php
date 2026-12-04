<?php

namespace Shippinno\Email;

use Psr\Log\AbstractLogger;

class RecordingLogger extends AbstractLogger
{
    public array $records = [];

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}
