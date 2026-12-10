<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use RuntimeException;

final class IdentityLinkNotifier implements IdentityNotifier
{
    private string $baseUrl;

    public function __construct(
        private readonly MailTransport $transport,
        string $applicationUrl,
    ) {
        $parts = parse_url($applicationUrl);
        if (
            !is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['https', 'http'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new RuntimeException('A valid application URL is required for identity email links.');
        }

        $this->baseUrl = rtrim($applicationUrl, '/');
    }

    public function sendEmailVerification(string $email, string $token): void
    {
        $this->assertToken($token);
        $url = $this->baseUrl . '/account/verify-email?token=' . rawurlencode($token);
        $this->transport->send(
            $email,
            'Confirm your Maison Privé account email',
            "Confirm your email address using the secure link below. The link expires in 24 hours.\n\n"
                . $url . "\n\nIf you did not request this account, you can ignore this message."
        );
    }

    public function sendPasswordReset(string $email, string $token): void
    {
        $this->assertToken($token);
        $url = $this->baseUrl . '/account/reset-password?token=' . rawurlencode($token);
        $this->transport->send(
            $email,
            'Reset your Maison Privé account password',
            "Use the secure link below to choose a new password. The link expires in 30 minutes.\n\n"
                . $url . "\n\nIf you did not request this reset, you can ignore this message."
        );
    }

    private function assertToken(string $token): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1) {
            throw new RuntimeException('Invalid identity email token.');
        }
    }
}
