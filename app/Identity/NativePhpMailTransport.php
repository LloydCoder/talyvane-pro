<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use RuntimeException;

final class NativePhpMailTransport implements MailTransport
{
    public function __construct(
        private readonly string $fromAddress,
        private readonly string $fromName,
    ) {
        if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/[\r\n]/', $fromName) === 1
            || trim($fromName) === '') {
            throw new RuntimeException('Invalid outbound email sender configuration.');
        }
    }

    public function send(string $recipient, string $subject, string $body): void
    {
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/[\r\n]/', $subject) === 1
            || $subject === '') {
            throw new RuntimeException('Invalid outbound email message.');
        }

        $encodedName = function_exists('mb_encode_mimeheader')
            ? mb_encode_mimeheader($this->fromName, 'UTF-8', 'B', "\r\n")
            : $this->fromName;
        $headers = [
            'From: ' . $encodedName . ' <' . $this->fromAddress . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];

        if (!mail($recipient, $subject, $body, implode("\r\n", $headers))) {
            throw new RuntimeException('The configured mail transport did not accept the message.');
        }
    }
}
