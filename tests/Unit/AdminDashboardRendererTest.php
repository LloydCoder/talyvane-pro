<?php

declare(strict_types=1);

use Talyvane\Admin\Presentation\AdminDashboardRenderer;

return [
    'renders aggregate-only admin dashboard metrics' => static function (): void {
        $html = (new AdminDashboardRenderer())->render([
            'account_statuses' => ['ACTIVE' => 7, 'PENDING_EMAIL' => 2, 'SUSPENDED' => 1],
            'verification_statuses' => ['PENDING' => 3, 'PASSED' => 4, 'NEEDS_REVIEW' => 1],
            'security_events_24h' => 5,
            'active_sessions' => 6,
        ]);

        foreach (['Administration overview', 'Active accounts', '7', 'Pending email', '2', 'Verification queue', '3', 'Profile moderation', 'Verification centre', 'Security events · 24 hours', '5'] as $expected) {
            if (!str_contains($html, $expected)) {
                throw new RuntimeException('Admin dashboard is missing expected aggregate metric: ' . $expected);
            }
        }
        if (preg_match('/(?:\$|€|£)\s?\d/', $html) === 1) {
            throw new RuntimeException('Admin dashboard must not display public rates or prices.');
        }
    },
    'does not render unknown status keys or caller supplied markup' => static function (): void {
        $html = (new AdminDashboardRenderer())->render([
            'account_statuses' => ['<script>alert(1)</script>' => 999],
            'verification_statuses' => [],
            'security_events_24h' => 0,
            'active_sessions' => 0,
        ]);

        if (str_contains($html, '<script>') || str_contains($html, 'alert(1)')) {
            throw new RuntimeException('Unknown status keys must never be rendered as markup.');
        }
    },
];
