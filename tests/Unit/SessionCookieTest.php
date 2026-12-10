<?php

declare(strict_types=1);

use Talyvane\Identity\Session\SessionCookie;

return [
    'uses host-only secure cookie attributes for HTTPS sessions' => static function (): void {
        $header = SessionCookie::issue(str_repeat('a', 43), true);
        foreach (['__Host-talyvane=', 'Path=/', 'HttpOnly', 'SameSite=Lax', 'Secure'] as $part) {
            if (!str_contains($header, $part)) {
                throw new RuntimeException('HTTPS session cookie is missing ' . $part);
            }
        }
        if (str_contains($header, 'Domain=')) {
            throw new RuntimeException('Session cookie must not set a Domain attribute.');
        }
    },
    'does not set Secure on explicitly local HTTP cookie and clears cookie safely' => static function (): void {
        $header = SessionCookie::issue(str_repeat('b', 43), false);
        if (!str_starts_with($header, 'talyvane_session=') || str_contains($header, 'Secure')) {
            throw new RuntimeException('Local HTTP session cookie settings are invalid.');
        }
        $clear = SessionCookie::clear(true);
        if (!str_contains($clear, 'Max-Age=0') || !str_contains($clear, 'Secure')) {
            throw new RuntimeException('Session cookie clearing must expire the secure cookie.');
        }
    },
];
