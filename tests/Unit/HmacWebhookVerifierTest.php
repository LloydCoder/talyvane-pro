<?php

declare(strict_types=1);

use Talyvane\Identity\Verification\HmacWebhookVerifier;

return [
    'accepts a valid timestamped HMAC signature' => static function (): void {
        $body = '{"event":"verification.updated"}';
        $secret = 'provider-test-secret';
        $timestamp = 1796880000;
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        if (!HmacWebhookVerifier::verify($body, 't=' . $timestamp . ',v1=' . $signature, $secret, $timestamp)) {
            throw new RuntimeException('Valid provider webhook signature was rejected.');
        }
    },
    'rejects tampering, stale timestamps and malformed signature headers' => static function (): void {
        $body = '{"event":"verification.updated"}';
        $secret = 'provider-test-secret';
        $timestamp = 1796880000;
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        if (HmacWebhookVerifier::verify($body . ' ', 't=' . $timestamp . ',v1=' . $signature, $secret, $timestamp)
            || HmacWebhookVerifier::verify($body, 't=' . $timestamp . ',v1=' . $signature, $secret, $timestamp + 600)
            || HmacWebhookVerifier::verify($body, 'bad-signature', $secret, $timestamp)) {
            throw new RuntimeException('Tampered, stale or malformed provider webhook was accepted.');
        }
    },
];
