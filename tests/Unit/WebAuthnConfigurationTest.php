<?php

declare(strict_types=1);

use Talyvane\Identity\WebAuthn\WebAuthnConfiguration;

return [
    'disabled WebAuthn configuration does not require production RP settings' => static function (): void {
        $config = WebAuthnConfiguration::fromValues(false, '', '');
        if ($config->enabled || $config->rpId !== '' || $config->origin !== '') {
            throw new RuntimeException('Disabled WebAuthn must remain inert without RP configuration.');
        }
    },
    'enabled WebAuthn requires a canonical HTTPS origin and exact RP host' => static function (): void {
        $config = WebAuthnConfiguration::fromValues(true, 'accounts.example.test', 'https://accounts.example.test:8443');
        if (!$config->enabled || $config->rpId !== 'accounts.example.test'
            || $config->origin !== 'https://accounts.example.test:8443') {
            throw new RuntimeException('WebAuthn must retain the exact HTTPS origin and RP ID.');
        }
    },
    'rejects HTTP origins when WebAuthn is enabled' => static function (): void {
        try {
            WebAuthnConfiguration::fromValues(true, 'example.test', 'http://example.test');
            throw new RuntimeException('An insecure origin was accepted.');
        } catch (InvalidArgumentException $exception) {
            if (!str_contains($exception->getMessage(), 'HTTPS')) {
                throw $exception;
            }
        }
    },
    'rejects RP ID mismatch and parent-domain broadening' => static function (): void {
        foreach ([
            ['example.test', 'https://accounts.example.test'],
            ['example.test', 'https://example.test.evil.invalid'],
        ] as [$rpId, $origin]) {
            try {
                WebAuthnConfiguration::fromValues(true, $rpId, $origin);
                throw new RuntimeException('An RP ID broader or different from the exact origin host was accepted.');
            } catch (InvalidArgumentException) {
                // Expected: no parent-domain or lookalike-origin expansion.
            }
        }
    },
    'rejects paths, query strings, fragments, credentials and IP literals in the RP origin' => static function (): void {
        foreach ([
            'https://example.test/app',
            'https://example.test/?next=/',
            'https://example.test/#fragment',
            'https://user@example.test',
            'https://127.0.0.1',
            'https://example.test:443',
        ] as $origin) {
            try {
                WebAuthnConfiguration::fromValues(true, 'example.test', $origin);
                throw new RuntimeException('A non-origin URL or IP RP identifier was accepted.');
            } catch (InvalidArgumentException) {
                // Expected.
            }
        }
    },

];
