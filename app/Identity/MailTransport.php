<?php

declare(strict_types=1);

namespace Talyvane\Identity;

interface MailTransport
{
    public function send(string $recipient, string $subject, string $body): void;
}
