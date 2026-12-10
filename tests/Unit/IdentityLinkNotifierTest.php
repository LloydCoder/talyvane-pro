<?php

declare(strict_types=1);

use Talyvane\Identity\IdentityLinkNotifier;
use Talyvane\Identity\MailTransport;

return [
    'sends purpose-specific verification and password-reset links with explicit expiry guidance' => static function (): void {
        $transport = new class implements MailTransport {
            public array $messages = [];
            public function send(string $recipient, string $subject, string $body): void
            {
                $this->messages[] = [$recipient, $subject, $body];
            }
        };

        $notifier = new IdentityLinkNotifier($transport, 'https://accounts.example.test');
        $token = str_repeat('a', 64);
        $notifier->sendEmailVerification('person@example.test', $token);
        $notifier->sendPasswordReset('person@example.test', $token);

        if (count($transport->messages) !== 2
            || !str_contains($transport->messages[0][2], '/account/verify-email?token=' . $token)
            || !str_contains($transport->messages[0][2], '24 hours')
            || !str_contains($transport->messages[1][2], '/account/reset-password?token=' . $token)
            || !str_contains($transport->messages[1][2], '30 minutes')) {
            throw new RuntimeException('Identity emails must contain the correct purpose-specific, expiring link.');
        }
    },
    'rejects unsafe application URLs and malformed tokens' => static function (): void {
        $transport = new class implements MailTransport {
            public function send(string $recipient, string $subject, string $body): void {}
        };

        foreach (['javascript:alert(1)', 'https://user:pass@example.test', 'https://example.test?next=bad'] as $url) {
            try {
                new IdentityLinkNotifier($transport, $url);
            } catch (RuntimeException) {
                continue;
            }
            throw new RuntimeException('Unsafe application URL was accepted.');
        }

        $notifier = new IdentityLinkNotifier($transport, 'https://accounts.example.test');
        try {
            $notifier->sendEmailVerification('person@example.test', 'short');
        } catch (RuntimeException) {
            return;
        }
        throw new RuntimeException('Malformed email token was accepted.');
    },
];
