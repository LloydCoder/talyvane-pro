<?php

declare(strict_types=1);

use Talyvane\Payments\Presentation\PaymentCoordinationRenderer;
use Talyvane\Presentation\ViewRenderer;

return [
    'payment workspaces are private and escape session CSRF tokens' => static function (): void {
        $renderer = new PaymentCoordinationRenderer();
        $admin = $renderer->admin('csrf-token-"-<script>');
        $client = $renderer->client('csrf-token-"-<script>');
        foreach ([$admin, $client] as $html) {
            if (!str_contains($html, 'noindex,nofollow')
                || !str_contains($html, 'name="csrf-token"')
                || str_contains($html, '<script>')) {
                throw new RuntimeException('Payment workspace must be private and must escape its CSRF token.');
            }
        }
        if (!str_contains($admin, 'Submit for independent review')
            || !str_contains($admin, 'Issue private instructions')
            || !str_contains($admin, 'Receipt review')
            || !str_contains($client, 'Payment arrangements')
            || !str_contains($client, 'Your private instructions')) {
            throw new RuntimeException('Admin and client payment workflows must expose their required task surfaces.');
        }
        if (str_contains($client, 'wallet address') || str_contains($client, 'bank account number')
            || str_contains($client, 'QR code') || str_contains($client, 'payment link')) {
            throw new RuntimeException('Client workspace must not publish generic payment credentials or payment links.');
        }
        $public = (new ViewRenderer())->render('home', [[
            'method_code' => 'BANK_TRANSFER',
            'provider_name' => 'Approved Test Bank',
            'asset_url' => '/assets/payment-methods/test-bank.png',
            'alt_text' => 'Approved Test Bank mark',
        ], [
            'method_code' => 'CARD',
            'provider_name' => 'Unverified',
            'asset_url' => '/assets/payment-methods/../../private.txt',
            'alt_text' => 'Unverified',
        ]]);
        if (!str_contains($public, 'src="/assets/payment-methods/test-bank.png"')
            || !str_contains($public, 'alt="Approved Test Bank mark"')
            || str_contains($public, 'private.txt')) {
            throw new RuntimeException('Public footer must render only path-validated approved marks.');
        }
    },
];
