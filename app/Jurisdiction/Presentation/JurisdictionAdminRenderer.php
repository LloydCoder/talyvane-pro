<?php

declare(strict_types=1);

namespace Talyvane\Jurisdiction\Presentation;

final class JurisdictionAdminRenderer
{
    /**
     * @param list<array<string,mixed>> $policies
     * @param list<array<string,mixed>> $imports
     */
    public function render(array $policies, array $imports, string $csrfToken): string
    {
        $policyRows = '';
        foreach ($policies as $policy) {
            $id = $this->escape($policy['id'] ?? '');
            $status = (string) ($policy['status'] ?? 'UNKNOWN');
            $policyRows .= '<article class="jurisdiction-record"><div class="jurisdiction-record-main">'
                . '<strong>' . $this->escape($policy['jurisdiction_code'] ?? '') . ' · '
                . $this->escape($policy['service_code'] ?? '') . '</strong>'
                . '<span>Version ' . $this->escape($policy['policy_version'] ?? '') . ' · '
                . $this->escape($policy['jurisdiction_level'] ?? '') . '</span>'
                . '<span class="jurisdiction-status">' . $this->escape($status) . '</span>'
                . '<small>Effective: ' . $this->escape($policy['effective_from'] ?? '')
                . ' · Evidence expires: ' . $this->escape($policy['evidence_expires_at'] ?? '') . '</small>'
                . '<small>Evidence reference: ' . $this->escape($policy['legal_evidence_reference'] ?? '') . '</small>'
                . '<small>Reason: ' . $this->escape($policy['approval_reason'] ?? '') . '</small>'
                . '</div><div class="jurisdiction-record-actions">';
            if ($status === 'DRAFT') {
                $policyRows .= $this->actionForm('/admin/jurisdiction/policies/' . rawurlencode((string) ($policy['id'] ?? '')) . '/submit', $csrfToken, 'Submit for review');
            } elseif ($status === 'PENDING_REVIEW') {
                $policyRows .= $this->actionForm('/admin/jurisdiction/policies/' . rawurlencode((string) ($policy['id'] ?? '')) . '/approve', $csrfToken, 'Approve');
            } elseif ($status === 'APPROVED') {
                $policyRows .= $this->actionForm('/admin/jurisdiction/policies/' . rawurlencode((string) ($policy['id'] ?? '')) . '/suspend', $csrfToken, 'Suspend');
                $policyRows .= $this->actionForm('/admin/jurisdiction/policies/' . rawurlencode((string) ($policy['id'] ?? '')) . '/expire', $csrfToken, 'Expire');
            }
            $policyRows .= '</div></article>';
        }
        if ($policyRows === '') {
            $policyRows = '<p class="jurisdiction-empty">No jurisdiction policies have been recorded.</p>';
        }

        $importRows = '';
        foreach ($imports as $import) {
            $status = (string) ($import['status'] ?? 'UNKNOWN');
            $importRows .= '<article class="jurisdiction-record"><div class="jurisdiction-record-main">'
                . '<strong>' . $this->escape($import['dataset_key'] ?? '') . ' · '
                . $this->escape($import['upstream_release'] ?? '') . '</strong>'
                . '<span>' . $this->escape($import['dataset_mode'] ?? '') . ' · '
                . $this->escape($status) . '</span>'
                . '<small>Records: ' . $this->escape($import['records_read'] ?? 0)
                . ' read, ' . $this->escape($import['records_accepted'] ?? 0) . ' accepted, '
                . $this->escape($import['records_rejected'] ?? 0) . ' rejected</small>'
                . '</div><div class="jurisdiction-record-actions">';
            $id = rawurlencode((string) ($import['id'] ?? ''));
            if ($status === 'STAGED') {
                $importRows .= $this->actionForm('/admin/reference-data/imports/' . $id . '/approve', $csrfToken, 'Approve import');
            } elseif ($status === 'APPROVED') {
                $importRows .= $this->actionForm('/admin/reference-data/imports/' . $id . '/promote', $csrfToken, 'Promote dataset');
            }
            $importRows .= '</div></article>';
        }
        if ($importRows === '') {
            $importRows = '<p class="jurisdiction-empty">No reference-data imports have been staged.</p>';
        }

        return '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="referrer" content="same-origin">
<title>Jurisdiction &amp; reference data — Administration</title>
<link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<div class="admin-main jurisdiction-admin-page">
<header class="admin-topbar"><a href="/admin">Administration overview</a><span class="secure-label">RESTRICTED CONFIGURATION</span></header>
<main id="main" class="admin-content">
<div class="page-heading"><div><p class="eyebrow">PHASE 8 · GOVERNANCE</p><h1>Jurisdiction &amp; reference data</h1><p>Reference data does not authorize a market. Every service requires a current, exact-scope, independently approved policy.</p></div><span class="status-chip">FAIL-CLOSED</span></div>
<div id="jurisdiction-status" class="jurisdiction-status-message" role="status" aria-live="polite"></div>
<section aria-labelledby="policy-create-heading">
<div class="section-heading"><h2 id="policy-create-heading">Create policy draft</h2><span>Independent approval required</span></div>
<form class="jurisdiction-form" data-admin-form method="post" action="/admin/jurisdiction/policies">
<input type="hidden" name="_csrf" value="' . $this->escape($csrfToken) . '">
<label>Jurisdiction code<input name="jurisdiction_code" required maxlength="8" placeholder="NG or NG-RI"></label>
<label>Jurisdiction level<select name="jurisdiction_level" required><option value="COUNTRY">Country</option><option value="SUBDIVISION">Subdivision</option></select></label>
<label>Service code<select name="service_code" required>' . $this->serviceOptions() . '</select></label>
<label>Effective from (UTC)<input name="effective_from" required placeholder="2026-12-12 00:00:00"></label>
<label>Effective until (UTC)<input name="effective_until" placeholder="Optional"></label>
<label>Legal evidence reference<input name="legal_evidence_reference" required maxlength="500" placeholder="Controlled evidence vault reference"></label>
<label>Evidence expires at (UTC)<input name="evidence_expires_at" required placeholder="2027-01-01 00:00:00"></label>
<label class="jurisdiction-form-wide">Reason<textarea name="reason" required maxlength="500" rows="2"></textarea></label>
<button type="submit">Create draft</button>
</form>
</section>
<section aria-labelledby="policy-list-heading">
<div class="section-heading"><h2 id="policy-list-heading">Jurisdiction policy registry</h2><span>Latest 100 records</span></div>
<div class="jurisdiction-record-list">' . $policyRows . '</div>
</section>
<section aria-labelledby="import-create-heading">
<div class="section-heading"><h2 id="import-create-heading">Stage reference dataset</h2><span>Three-person control</span></div>
<p class="jurisdiction-help">Upload the permitted source artifact and normalized records. The original artifact is checksum-verified and not retained. Verify the dataset licence before staging; never bundle restricted source collections.</p>
<form class="jurisdiction-form" data-admin-form method="post" enctype="multipart/form-data" action="/admin/reference-data/imports">
<input type="hidden" name="_csrf" value="' . $this->escape($csrfToken) . '">
<label>Dataset<select name="dataset_key" required><option>COUNTRY</option><option>SUBDIVISION</option><option>CURRENCY</option><option>LOCALE</option><option>LOCALE_LABEL</option><option>TIMEZONE</option><option>PHONE</option></select></label>
<label>Import mode<select name="dataset_mode" required><option>SNAPSHOT</option><option>DELTA</option></select></label>
<label>Schema version<input name="schema_version" required value="1.0"></label>
<label>Source publisher<input name="source_publisher" required maxlength="160"></label>
<label>Source URL<input name="source_url" type="url" required maxlength="500"></label>
<label>Upstream release<input name="upstream_release" required maxlength="80"></label>
<label>Retrieved at (UTC)<input name="retrieved_at" required placeholder="2026-12-12 00:00:00"></label>
<label>Source SHA-256<input name="source_sha256" required pattern="[a-fA-F0-9]{64}" maxlength="64"></label>
<label>Normalized records SHA-256<input name="normalized_records_sha256" required pattern="[a-fA-F0-9]{64}" maxlength="64"></label>
<label>Licence identifier<input name="license_id" required maxlength="80"></label>
<label>Licence URL<input name="license_url" type="url" required maxlength="500"></label>
<label>Attribution text<input name="attribution_text" required maxlength="1000"></label>
<label>Importer version<input name="importer_version" required maxlength="80"></label>
<label>Source revision<input name="source_revision" required maxlength="80"></label>
<label>Source artifact<input type="file" name="source_artifact" required></label>
<label class="jurisdiction-form-wide">Normalized records JSON<textarea name="records_json" required rows="8" spellcheck="false" placeholder='[{"currency_code":"NGN","numeric_code":"566","minor_unit":2}]'></textarea></label>
<button type="submit">Stage import</button>
</form>
</section>
<section aria-labelledby="import-list-heading">
<div class="section-heading"><h2 id="import-list-heading">Reference-data import history</h2><span>Latest 100 records</span></div>
<div class="jurisdiction-record-list">' . $importRows . '</div>
</section>
<p class="privacy-note">A staged dataset is not active until separately reviewed and promoted. A promoted reference dataset never changes jurisdiction policy status or activates a service.</p>
</main>
<footer class="admin-footer">Internal administration · Every state change is permission checked and audited.</footer>
</div>
<script src="/assets/js/admin-jurisdiction.js" defer></script>
</body>
</html>';
    }

    private function actionForm(string $action, string $csrfToken, string $label): string
    {
        return '<form data-admin-form method="post" action="' . $this->escape($action) . '">'
            . '<input type="hidden" name="_csrf" value="' . $this->escape($csrfToken) . '">'
            . '<label class="jurisdiction-reason">Reason<input name="reason" required maxlength="500"></label>'
            . '<button type="submit">' . $this->escape($label) . '</button></form>';
    }

    private function serviceOptions(): string
    {
        $services = [
            'COMPANIONSHIP', 'PROFILE_PUBLICATION', 'MEDIA_PUBLICATION', 'BOOKING', 'PAYMENTS',
            'MEMBERSHIPS', 'ADVERTISING', 'COMMUNICATIONS', 'AGE_ASSURANCE', 'DATA_RETENTION',
        ];
        $html = '';
        foreach ($services as $service) {
            $html .= '<option value="' . $service . '">' . $service . '</option>';
        }
        return $html;
    }

    private function escape(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            $value = '';
        }
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
