<?php

declare(strict_types=1);

namespace Talyvane\Core\Security;

final class SecurityHeaders
{
    /** @return array<string, string> */
    public static function forRequest(bool $isHttps): array
    {
        $headers = [
            'Content-Security-Policy' => "default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; font-src 'self'; connect-src 'self'",
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];

        if ($isHttps) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
            $headers['Content-Security-Policy'] .= '; upgrade-insecure-requests';
        }

        return $headers;
    }

    public static function apply(?bool $isHttps = null): void
    {
        $https = $isHttps ?? (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off');
        header_remove('X-Powered-By');
        foreach (self::forRequest($https) as $name => $value) {
            header($name . ': ' . $value, true);
        }
    }
}
