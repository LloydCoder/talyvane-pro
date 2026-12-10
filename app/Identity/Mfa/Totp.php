<?php

declare(strict_types=1);

namespace Talyvane\Identity\Mfa;

use InvalidArgumentException;

final class Totp
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(int $bytes = 20): string
    {
        if ($bytes < 20 || $bytes > 64) {
            throw new InvalidArgumentException('TOTP secret size must be between 20 and 64 bytes.');
        }

        return self::base32Encode(random_bytes($bytes));
    }

    public static function codeAt(string $secret, int $timestamp, int $period = 30, int $digits = 6): string
    {
        if ($timestamp < 0 || $period < 1 || !in_array($digits, [6, 8], true)) {
            throw new InvalidArgumentException('Invalid TOTP parameters.');
        }

        $key = self::base32Decode($secret);
        $counter = intdiv($timestamp, $period);
        $high = intdiv($counter, 4294967296);
        $low = $counter % 4294967296;
        $message = pack('N2', $high, $low);
        $hash = hash_hmac('sha1', $message, $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function verify(string $secret, string $code, int $timestamp, int $window = 1): ?int
    {
        if (preg_match('/\A[0-9]{6}\z/D', $code) !== 1 || $window < 0 || $window > 2 || $timestamp < 0) {
            return null;
        }

        $currentStep = intdiv($timestamp, 30);
        for ($offset = -$window; $offset <= $window; ++$offset) {
            $step = $currentStep + $offset;
            if ($step < 0) {
                continue;
            }

            $expected = self::codeAt($secret, $step * 30);
            if (hash_equals($expected, $code)) {
                return $step;
            }
        }

        return null;
    }

    private static function base32Encode(string $input): string
    {
        $bits = '';
        foreach (str_split($input) as $character) {
            $bits .= str_pad(decbin(ord($character)), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';
        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) === 5) {
                $encoded .= self::BASE32[bindec($chunk)];
            } elseif ($chunk !== '') {
                $encoded .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
            }
        }

        return $encoded;
    }

    private static function base32Decode(string $input): string
    {
        $input = strtoupper(rtrim($input, '='));
        if ($input === '' || preg_match('/\A[A-Z2-7]+\z/D', $input) !== 1) {
            throw new InvalidArgumentException('Invalid base32 TOTP secret.');
        }

        $bits = '';
        foreach (str_split($input) as $character) {
            $position = strpos(self::BASE32, $character);
            if ($position === false) {
                throw new InvalidArgumentException('Invalid base32 TOTP secret.');
            }
            $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
        }

        $decoded = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $decoded .= chr(bindec($chunk));
            }
        }

        if (strlen($decoded) < 20) {
            throw new InvalidArgumentException('TOTP secret must contain at least 160 bits.');
        }

        return $decoded;
    }
}
