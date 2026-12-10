<?php

declare(strict_types=1);

namespace Talyvane\Identity\Verification;

final class HmacWebhookVerifier
{
    public static function verify(
        string $rawBody,
        string $signatureHeader,
        string $secret,
        ?int $now = null,
        int $toleranceSeconds = 300,
    ): bool {
        if ($secret === '' || $toleranceSeconds < 1 || $toleranceSeconds > 900) {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            if ($pair[0] === 't' && preg_match('/\A[0-9]{1,12}\z/D', $pair[1]) === 1) {
                $timestamp = (int) $pair[1];
            } elseif ($pair[0] === 'v1' && preg_match('/\A[a-f0-9]{64}\z/iD', $pair[1]) === 1) {
                $signatures[] = strtolower($pair[1]);
            }
        }

        $now ??= time();
        if ($timestamp === null || $signatures === [] || abs($now - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
