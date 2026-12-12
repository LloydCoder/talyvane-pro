<?php

declare(strict_types=1);

namespace Talyvane\Admin\Presentation;

final class AdminDashboardRenderer
{
    private const ACCOUNT_LABELS = [
        'ACTIVE' => 'Active accounts',
        'PENDING_EMAIL' => 'Pending email',
        'SUSPENDED' => 'Suspended accounts',
        'DISABLED' => 'Disabled accounts',
        'DELETION_PENDING' => 'Deletion requests',
    ];

    private const VERIFICATION_LABELS = [
        'PENDING' => 'Pending review',
        'NEEDS_REVIEW' => 'Needs review',
        'PASSED' => 'Passed',
        'FAILED' => 'Failed',
        'REVOKED' => 'Revoked',
        'EXPIRED' => 'Expired',
    ];

    /**
     * @param array{
     *   account_statuses?: array<string, int>,
     *   verification_statuses?: array<string, int>,
     *   security_events_24h?: int,
     *   active_sessions?: int
     * } $metrics
     */
    public function render(array $metrics, bool $paymentCoordinationEnabled = false): string
    {
        $accounts = $this->cards(self::ACCOUNT_LABELS, $metrics['account_statuses'] ?? []);
        $verification = $this->cards(self::VERIFICATION_LABELS, $metrics['verification_statuses'] ?? []);
        $events = $this->safeCount($metrics['security_events_24h'] ?? 0);
        $sessions = $this->safeCount($metrics['active_sessions'] ?? 0);

        return '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#101113">
<title>Administration overview — Maison Privé</title>
<link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<aside class="admin-sidebar" aria-label="Administration navigation">
<a class="admin-brand" href="/admin"><span class="brand-mark" aria-hidden="true">MP</span><span>MAISON PRIVÉ<small>ADMINISTRATION</small></span></a>
<nav><a class="active" href="/admin" aria-current="page">Overview</a><span class="nav-section">OPERATIONS</span><a class="nav-item" href="/admin/profile-queue">Profile moderation</a><a class="nav-item" href="/admin/media-queue">Private media review</a><a class="nav-item" href="/admin/verification-queue">Verification centre</a>' . ($paymentCoordinationEnabled ? '<a class="nav-item" href="/admin/payments">Payment coordination</a>' : '') . '<span class="nav-item">Accounts</span><span class="nav-item">Security centre</span><span class="nav-section">CONFIGURATION</span><a class="nav-item" href="/admin/jurisdiction">Jurisdiction &amp; reference data</a><span class="nav-item">Website &amp; themes</span></nav>
<div class="sidebar-foot">Restricted staff workspace<br>Every action is permission checked.</div>
</aside>
<div class="admin-main">
<header class="admin-topbar"><span>Control plane <span aria-hidden="true">/</span> Overview</span><span class="secure-label">SECURE WORKSPACE</span></header>
<main id="main" class="admin-content">
<div class="page-heading"><div><p class="eyebrow">PLATFORM OPERATIONS</p><h1>Administration overview</h1><p>Aggregate operational signals. Sensitive account and verification records remain access-scoped.</p></div><span class="status-chip">MFA SESSION</span></div>
<section aria-labelledby="accounts-heading"><div class="section-heading"><h2 id="accounts-heading">Accounts</h2><span>Current totals</span></div><div class="metric-grid">' . $accounts . '</div></section>
<section aria-labelledby="verification-heading"><div class="section-heading"><h2 id="verification-heading">Verification queue</h2><span>Current case totals</span></div><div class="metric-grid">' . $verification . '</div></section>
<section aria-labelledby="security-heading"><div class="section-heading"><h2 id="security-heading">Security &amp; access</h2><span>Operational signals</span></div><div class="metric-grid">
<article class="metric-card"><span>Security events · 24 hours</span><strong>' . $events . '</strong><small>Aggregate count only</small></article>
<article class="metric-card"><span>Active sessions</span><strong>' . $sessions . '</strong><small>Unrevoked and unexpired</small></article>
</div></section>
<p class="privacy-note">This dashboard does not display passwords, session tokens, MFA secrets, identity documents, private locations or raw security fingerprints.</p>
</main>
<footer class="admin-footer">Maison Privé · Internal administration · Access is logged and monitored</footer>
</div>
</body>
</html>';
    }

    /** @param array<string, string> $labels @param array<string, int> $values */
    private function cards(array $labels, array $values): string
    {
        $html = '';
        foreach ($labels as $key => $label) {
            $count = $this->safeCount($values[$key] ?? 0);
            $html .= '<article class="metric-card"><span>' . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</span><strong>' . $count . '</strong><small>Aggregate count only</small></article>';
        }

        return $html;
    }

    private function safeCount(mixed $value): int
    {
        return is_int($value) ? max(0, $value) : 0;
    }
}
