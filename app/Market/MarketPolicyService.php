<?php

declare(strict_types=1);

namespace Talyvane\Market;

use PDO;

final class MarketPolicyService
{
    private readonly MarketPolicyAuditLedger $auditLedger;

    public function __construct(private readonly PDO $pdo, ?string $auditHmacKey = null)
    {
        $this->auditLedger = new MarketPolicyAuditLedger($pdo, $auditHmacKey);
    }

    public function isEnabled(string $jurisdictionCode, string $serviceCode, ?int $now = null): bool
    {
        return $this->decision($jurisdictionCode, $serviceCode, $now)->allowed;
    }

    public function assertEnabled(string $jurisdictionCode, string $serviceCode, ?int $now = null): MarketPolicyDecision
    {
        $decision = $this->decision($jurisdictionCode, $serviceCode, $now);
        if (!$decision->allowed) {
            throw new MarketPolicyDenied($decision->reasonCode);
        }
        return $decision;
    }

    public function decision(string $jurisdictionCode, string $serviceCode, ?int $now = null): MarketPolicyDecision
    {
        $now ??= time();
        if ($jurisdictionCode === '' || $jurisdictionCode !== trim($jurisdictionCode)
            || strlen($jurisdictionCode) > 32
            || !preg_match('/^[A-Z0-9-]+$/D', $jurisdictionCode)) {
            return MarketPolicyDecision::deny('INVALID_JURISDICTION');
        }
        $serviceCode = strtoupper($serviceCode);
        if (!MarketServiceCode::isKnown($serviceCode)) {
            return MarketPolicyDecision::deny('UNKNOWN_SERVICE');
        }

        $query = $this->pdo->prepare(
            'SELECT j.id AS jurisdiction_id, j.status AS jurisdiction_status,
                    s.is_active AS service_active, s.policy_schema_version,
                    c.state AS current_state, c.policy_version_id,
                    v.id AS id, v.id AS version_id, v.service_code, v.version_number,
                    v.enabled, v.schema_version, v.policy_payload_json,
                    v.snapshot_hash, v.snapshot_hmac, v.created_at,
                    v.legal_evidence_reference, v.legal_reviewed_by, v.legal_reviewed_at,
                    v.legal_evidence_expires_at, v.effective_from, v.effective_until, v.created_by,
                    w.state AS workflow_state, w.approved_by, w.approved_at
             FROM jurisdictions j
             INNER JOIN market_service_catalog s ON s.service_code = :service
             LEFT JOIN market_service_policy_current c
               ON c.jurisdiction_id = j.id AND c.service_code = s.service_code
             LEFT JOIN market_service_policy_versions v
               ON v.id = c.policy_version_id
              AND v.jurisdiction_id = j.id
              AND v.service_code = s.service_code
             LEFT JOIN market_service_policy_workflow w ON w.policy_version_id = v.id
             WHERE j.jurisdiction_code = :jurisdiction
             LIMIT 1'
        );
        $query->execute(['service' => $serviceCode, 'jurisdiction' => $jurisdictionCode]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return MarketPolicyDecision::deny('UNKNOWN_JURISDICTION_OR_SERVICE');
        }
        if ($row['jurisdiction_status'] !== 'ACTIVE') {
            return MarketPolicyDecision::deny('JURISDICTION_INACTIVE');
        }
        if ((int) $row['service_active'] !== 1) {
            return MarketPolicyDecision::deny('SERVICE_INACTIVE');
        }
        if ($row['current_state'] !== 'APPROVED' || $row['workflow_state'] !== 'APPROVED') {
            return MarketPolicyDecision::deny('POLICY_NOT_APPROVED');
        }
        if (!is_string($row['version_id']) || !is_string($row['approved_by'])
            || !is_string($row['created_by']) || hash_equals($row['created_by'], $row['approved_by'])
            || $row['approved_at'] === null || (string) $row['approved_at'] > gmdate('Y-m-d H:i:s', $now)) {
            return MarketPolicyDecision::deny('POLICY_APPROVAL_INVALID');
        }
        if ((int) $row['enabled'] !== 1) {
            return MarketPolicyDecision::deny('POLICY_DISABLED');
        }
        if (!is_string($row['legal_evidence_reference']) || trim($row['legal_evidence_reference']) === ''
            || !is_string($row['legal_reviewed_by']) || trim($row['legal_reviewed_by']) === ''
            || $row['legal_reviewed_at'] === null || $row['legal_evidence_expires_at'] === null
            || (string) $row['legal_reviewed_at'] > gmdate('Y-m-d H:i:s', $now)
            || (string) $row['legal_reviewed_at'] > (string) $row['effective_from']
            || (string) $row['legal_evidence_expires_at'] <= (string) $row['effective_from']
            || ($row['effective_until'] !== null
                && (string) $row['legal_evidence_expires_at'] < (string) $row['effective_until'])) {
            return MarketPolicyDecision::deny('LEGAL_EVIDENCE_MISSING');
        }

        $nowDate = gmdate('Y-m-d H:i:s', $now);
        if ((string) $row['effective_from'] > $nowDate
            || ($row['effective_until'] !== null && (string) $row['effective_until'] <= $nowDate)) {
            return MarketPolicyDecision::deny('POLICY_OUTSIDE_EFFECTIVE_WINDOW');
        }
        if ((string) $row['legal_evidence_expires_at'] <= $nowDate) {
            return MarketPolicyDecision::deny('LEGAL_EVIDENCE_EXPIRED');
        }
        if ((int) $row['schema_version'] !== (int) $row['policy_schema_version']) {
            return MarketPolicyDecision::deny('UNSUPPORTED_POLICY_SCHEMA');
        }

        $payload = json_decode((string) $row['policy_payload_json'], true);
        if (!is_array($payload)
            || !MarketPolicyPayloadValidator::isValid($serviceCode, true, $payload, (int) $row['schema_version'])) {
            return MarketPolicyDecision::deny('INVALID_POLICY_PAYLOAD');
        }

        if (!$this->auditLedger->isConfigured()) {
            return MarketPolicyDecision::deny('AUDIT_KEY_UNCONFIGURED');
        }
        if (!$this->auditLedger->verifyPolicySnapshot($row)) {
            return MarketPolicyDecision::deny('POLICY_SNAPSHOT_INVALID');
        }
        if (!$this->auditLedger->verifyScope((string) $row['jurisdiction_id'], $serviceCode)) {
            return MarketPolicyDecision::deny('AUDIT_CHAIN_INVALID');
        }

        return MarketPolicyDecision::allow((string) $row['version_id'], $payload);
    }
}
