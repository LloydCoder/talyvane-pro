<?php

declare(strict_types=1);

use Talyvane\Core\Security\SecurityHeaders;

return [
    'uses a restrictive content security policy without unsafe inline' => static function (): void {
        $headers = SecurityHeaders::forRequest(false);
        $csp = $headers['Content-Security-Policy'] ?? '';
        if (!str_contains($csp, "default-src 'self'") || str_contains($csp, 'unsafe-inline') || str_contains($csp, 'unsafe-eval')) {
            throw new RuntimeException('Expected a restrictive CSP without unsafe-inline or unsafe-eval.');
        }
    },
    'does not send HSTS on a non-HTTPS request' => static function (): void {
        $headers = SecurityHeaders::forRequest(false);
        if (isset($headers['Strict-Transport-Security'])) {
            throw new RuntimeException('HSTS must only be sent for HTTPS requests.');
        }
    },
    'sends HSTS on an HTTPS request' => static function (): void {
        $headers = SecurityHeaders::forRequest(true);
        if (!isset($headers['Strict-Transport-Security'])) {
            throw new RuntimeException('Expected HSTS for HTTPS requests.');
        }
    },
];
