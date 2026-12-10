<?php

declare(strict_types=1);

use Talyvane\Core\Support\Preflight;

$restoreEnvironment = static function (string $key, string|false $value): void {
    if ($value === false) {
        putenv($key);
        unset($_ENV[$key]);
        return;
    }

    putenv($key . '=' . $value);
    $_ENV[$key] = $value;
};

return [
    'reports runtime configuration and private storage checks' => static function (): void {
        $checks = Preflight::inspect(dirname(__DIR__, 2) . '/storage');

        foreach ([
            'php_version',
            'pdo',
            'pdo_mysql',
            'openssl',
            'fileinfo',
            'argon2id',
            'app_environment',
            'app_key',
            'app_url',
            'database_config',
            'storage_private',
            'storage_writable',
        ] as $key) {
            if (!isset($checks[$key]['ok'], $checks[$key]['detail'])) {
                throw new RuntimeException('Missing preflight check: ' . $key);
            }
        }
    },
    'requires the Argon2id algorithm in the runtime preflight' => static function (): void {
        $checks = Preflight::inspect(dirname(__DIR__, 2) . '/storage');
        $supported = defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true);

        if ($checks['argon2id']['ok'] !== $supported || !$supported) {
            throw new RuntimeException('The configured PHP runtime must support Argon2id.');
        }
    },
    'rejects invalid APP_DEBUG values' => static function () use ($restoreEnvironment): void {
        $previous = getenv('APP_DEBUG');
        putenv('APP_DEBUG=not-a-boolean');

        try {
            $checks = Preflight::inspect(dirname(__DIR__, 2) . '/storage');
            if ($checks['app_environment']['ok']) {
                throw new RuntimeException('Invalid APP_DEBUG value accepted.');
            }
        } finally {
            $restoreEnvironment('APP_DEBUG', $previous);
        }
    },
    'requires debug to be disabled in staging' => static function () use ($restoreEnvironment): void {
        $previousEnvironment = getenv('APP_ENV');
        $previousDebug = getenv('APP_DEBUG');
        putenv('APP_ENV=staging');
        putenv('APP_DEBUG=true');

        try {
            $checks = Preflight::inspect(dirname(__DIR__, 2) . '/storage');
            if ($checks['app_environment']['ok']) {
                throw new RuntimeException('Debug mode accepted in staging.');
            }
        } finally {
            $restoreEnvironment('APP_ENV', $previousEnvironment);
            $restoreEnvironment('APP_DEBUG', $previousDebug);
        }
    },
    'requires a 256-bit hex application key' => static function () use ($restoreEnvironment): void {
        $previous = getenv('APP_KEY');
        putenv('APP_KEY=too-short');

        try {
            $checks = Preflight::inspect(dirname(__DIR__, 2) . '/storage');
            if ($checks['app_key']['ok']) {
                throw new RuntimeException('Weak application key accepted.');
            }
        } finally {
            $restoreEnvironment('APP_KEY', $previous);
        }
    },
    'rejects non-web application URL schemes' => static function () use ($restoreEnvironment): void {
        $previous = getenv('APP_URL');
        putenv('APP_URL=javascript://example.test');

        try {
            $checks = Preflight::inspect(dirname(__DIR__, 2) . '/storage');
            if ($checks['app_url']['ok']) {
                throw new RuntimeException('Unsafe application URL scheme accepted.');
            }
        } finally {
            $restoreEnvironment('APP_URL', $previous);
        }
    },
];
