<?php

declare(strict_types=1);

use Talyvane\Jurisdiction\Presentation\JurisdictionAdminRenderer;

return [
    'jurisdiction admin renderer exposes policy lifecycle and reference import controls' => static function (): void {
        $renderer = new JurisdictionAdminRenderer();
        $html = $renderer->render([
            [
                'id' => 'policy-1',
                'jurisdiction_code' => 'NG',
                'jurisdiction_level' => 'COUNTRY',
                'service_code' => 'BOOKING',
                'policy_version' => 2,
                'status' => 'DRAFT',
                'effective_from' => '2026-12-12 00:00:00',
                'effective_until' => null,
                'legal_evidence_reference' => 'vault://legal/ng/booking',
                'evidence_expires_at' => '2027-01-01 00:00:00',
                'approval_reason' => 'Awaiting review',
            ],
        ], [
            [
                'id' => 'import-1',
                'dataset_key' => 'CURRENCY',
                'dataset_mode' => 'SNAPSHOT',
                'upstream_release' => '2026-09',
                'status' => 'STAGED',
                'records_read' => 180,
                'records_accepted' => 180,
                'records_rejected' => 0,
            ],
        ], 'csrf<&token');
        foreach ([
            'Jurisdiction policy registry',
            'Reference-data import history',
            '/admin/jurisdiction/policies',
            '/admin/reference-data/imports',
            'policy-1',
            'import-1',
            'BOOKING',
            'CURRENCY',
            'csrf&lt;&amp;token',
            'source_artifact',
            'records_json',
        ] as $expected) {
            if (!str_contains($html, $expected)) {
                throw new RuntimeException('Jurisdiction administration UI is missing expected control or escaped value: ' . $expected);
            }
        }
        if (str_contains($html, 'csrf<&token')) {
            throw new RuntimeException('CSRF values must be HTML escaped.');
        }
    },
    'jurisdiction admin renderer escapes all database-sourced content' => static function (): void {
        $html = (new JurisdictionAdminRenderer())->render([
            [
                'id' => 'policy-x',
                'jurisdiction_code' => '<script>alert(1)</script>',
                'jurisdiction_level' => 'COUNTRY',
                'service_code' => 'BOOKING',
                'policy_version' => 1,
                'status' => 'DRAFT',
                'effective_from' => '2026-12-12 00:00:00',
                'effective_until' => null,
                'legal_evidence_reference' => 'vault://evidence',
                'evidence_expires_at' => '2027-01-01 00:00:00',
                'approval_reason' => 'Safe reason',
            ],
        ], [], 'safe-token');
        if (str_contains($html, '<script>alert(1)</script>')
            || !str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;')) {
            throw new RuntimeException('Database-sourced jurisdiction values must be contextually escaped.');
        }
    },
];
