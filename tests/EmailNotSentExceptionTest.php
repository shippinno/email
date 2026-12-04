<?php

namespace Shippinno\Email;

use PHPUnit\Framework\TestCase;
use RuntimeException;

class EmailNotSentExceptionTest extends TestCase
{
    public function testItListsRecipientsInMessage()
    {
        $previous = new RuntimeException;
        $e = new EmailNotSentException(['a@example.com', 'b@example.com'], $previous);

        $this->assertSame(['a@example.com', 'b@example.com'], $e->recipients());
        $this->assertSame('Failed to send email. Recipients: a@example.com, b@example.com', $e->getMessage());
        $this->assertSame($previous, $e->getPrevious());
    }

    public function testItHasNoRecipientsByDefault()
    {
        $e = new EmailNotSentException;

        $this->assertSame([], $e->recipients());
        $this->assertSame('Failed to send email.', $e->getMessage());
    }

    public function testItTreatsNullRecipientsAsEmpty()
    {
        $e = new EmailNotSentException(null);

        $this->assertSame([], $e->recipients());
        $this->assertSame('Failed to send email.', $e->getMessage());
    }
}
