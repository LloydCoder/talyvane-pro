<?php

declare(strict_types=1);

namespace Talyvane\Core\Support;

use Throwable;
use Talyvane\Core\Database\DatabaseConfig;

final class Preflight
{
    /**
     * @return array<string, array{ok: bool, detail: string}>
     */
    public static function inspect(string $storagePath): array
    {
        $storage = realpath($storagePath) ?: $storagePath;
        $public = realpath(dirname(__DIR__, 3) . '/public');
        $private = $public !== false
            && !str_starts_with($storage . DIRECTORY_SEPARATOR, rtrim($public, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);

        $environment = (string) (getenv('APP_ENV') ?: 'production');
        $debugValue = getenv('APP_DEBUG');
        $debug = $debugValue === false
            ? false
            : filter_var($debugValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        $url = (string) (getenv('APP_URL') ?: '');
        $urlParts = parse_url($url);
        $appKey = (string) (getenv('APP_KEY') ?: '');
        $databaseValid = true;

        try {
            DatabaseConfig::fromEnvironment();
        } catch (Throwable) {
            $databaseValid = false;
        }

        $appEnvironmentValid = in_array($environment, ['production', 'staging', 'local', 'testing'], true)
            && $debug !== null
            && (in_array($environment, ['local', 'testing'], true) || $debug === false);

        $scheme = is_array($urlParts) && isset($urlParts['scheme'])
            ? strtolower($urlParts['scheme'])
            : '';

        $urlValid = is_array($urlParts)
            && isset($urlParts['host'])
            && in_array($scheme, ['http', 'https'], true)
            && !isset($urlParts['user'])
            && !isset($urlParts['pass']);

        $secureUrl = $urlValid && ($environment !== 'production' || $scheme === 'https');
        $keyValid = preg_match('/^[a-f0-9]{64}$/iD', $appKey) === 1;
        $argon2idSupported = defined('PASSWORD_ARGON2ID')
            && in_array('argon2id', password_algos(), true);

        return [
            'php_version' => [
                'ok' => PHP_VERSION_ID >= 80500,
                'detail' => PHP_VERSION,
            ],
            'pdo' => [
                'ok' => extension_loaded('pdo'),
                'detail' => extension_loaded('pdo') ? 'loaded' : 'missing',
            ],
            'pdo_mysql' => [
                'ok' => extension_loaded('pdo_mysql'),
                'detail' => extension_loaded('pdo_mysql') ? 'loaded' : 'missing',
            ],
            'openssl' => [
                'ok' => extension_loaded('openssl'),
                'detail' => extension_loaded('openssl') ? 'loaded' : 'missing',
            ],
            'fileinfo' => [
                'ok' => extension_loaded('fileinfo'),
                'detail' => extension_loaded('fileinfo') ? 'loaded' : 'missing',
            ],
            'argon2id' => [
                'ok' => $argon2idSupported,
                'detail' => $argon2idSupported ? 'available' : 'missing; install the PHP Argon2 extension',
            ],
            'app_environment' => [
                'ok' => $appEnvironmentValid,
                'detail' => $appEnvironmentValid ? 'valid environment and debug mode' : 'invalid environment or debug configuration',
            ],
            'app_key' => [
                'ok' => $keyValid,
                'detail' => $keyValid ? 'configured' : 'missing or invalid key format',
            ],
            'app_url' => [
                'ok' => $secureUrl,
                'detail' => $secureUrl ? 'valid application URL' : 'missing, invalid or production URL is not HTTPS',
            ],
            'database_config' => [
                'ok' => $databaseValid,
                'detail' => $databaseValid ? 'required connection settings present' : 'database settings missing or invalid',
            ],
            'storage_private' => [
                'ok' => $private,
                'detail' => $private ? 'outside public directory' : 'public root unresolved or storage not private',
            ],
            'storage_writable' => [
                'ok' => is_dir($storagePath) ? is_writable($storagePath) : is_writable(dirname($storagePath)),
                'detail' => 'private storage write access',
            ],
        ];
    }
}
