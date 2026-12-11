<?php

declare(strict_types=1);

namespace Talyvane\Market;

use DomainException;
use PDO;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionIdentity;
use Talyvane\Identity\Session\SessionService;

final class MarketPolicyAdminService
{
    private const SYSTEM_ACTOR_ID = '00000000-0000-4000-8000-000000000000';
    private readonly MarketPolicyAuditLedger $auditLedger;

    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        ?string $auditHmacKey = null
    ) {
        $this->auditLedger = new MarketPolicyAuditLedger($pdo, $auditHmacKey);
    }

    /**
     * @param array<string, mixed> $policyPayload
     */
    public function createDraft(
        string $sessionToken,
        string $jurisdictionCode,
        string $serviceCode,
        bool $enabled,
        array $policyPayload,
        int $effectiveFrom,
        ?int $effectiveUntil,
        ?string $legalEvidenceReference,
        ?string $legalReviewedBy,
        ?int $legalReviewedAt,
        ?int $legalEvidenceExpiresAt,
        int $now
    ): string {
        $actor = $this->requireActor($sessionToken, 'market.policy.manage', $now);
        $jurisdictionCode = $this->normalizeJurisdictionCode($jurisdictionCode);
        $serviceCode = strtoupper($serviceCode);
        if (!MarketServiceCode::isKnown($serviceCode)
            || !MarketPolicyPayloadValidator::isValid($serviceCode, false, $policyPayload, 1)) {
            throw new DomainException('The market policy draft is invalid.');
        }
        if ($effectiveFrom < $now || ($effectiveUntil !== null && $effectiveUntil <= $effectiveFrom)) {
            throw new DomainException('The market policy effective window is invalid.');
        }
        foreach ([$legalEvidenceReference, $legalReviewedBy] as $optionalText) {
            if ($optionalText !== null && (trim($optionalText) === '' || strlen($optionalText) > 255)) {
                throw new DomainException('The legal evidence metadata is invalid.');
            }
        }
        $payloadJson = json_encode(
            $policyPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (strlen($payloadJson) > 16384) {
            throw new DomainException('The market policy payload is too large.');
        }

        $jurisdiction = $this->pdo->prepare(
            "SELECT id FROM jurisdictions
             WHERE jurisdiction_code = :code AND status = 'ACTIVE' LIMIT 1"
        );
        $jurisdiction->execute(['code' => $jurisdictionCode]);
        $jurisdictionId = $jurisdiction->fetchColumn();
        if (!is_string($jurisdictionId)) {
            throw new DomainException('The exact jurisdiction is not present in the active reference registry.');
        }

        $service = $this->pdo->prepare(
            'SELECT policy_schema_version FROM market_service_catalog
             WHERE service_code = :service AND is_active = 1 LIMIT 1'
        );
        $service->execute(['service' => $serviceCode]);
        $schemaVersion = $service->fetchColumn();
        if (!is_string($schemaVersion) && !is_int($schemaVersion)) {
            throw new DomainException('The market service is not enabled for policy management.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'INSERT IGNORE INTO market_service_policy_sequences
                 (jurisdiction_id, service_code, last_version, updated_at)
                 VALUES (:jurisdiction, :service, 0, :updated)'
            )->execute([
                'jurisdiction' => $jurisdictionId,
                'service' => $serviceCode,
                'updated' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $sequence = $this->pdo->prepare(
                'SELECT last_version FROM market_service_policy_sequences
                 WHERE jurisdiction_id = :jurisdiction AND service_code = :service FOR UPDATE'
            );
            $sequence->execute(['jurisdiction' => $jurisdictionId, 'service' => $serviceCode]);
            $lastVersion = $sequence->fetchColumn();
            if (!is_string($lastVersion) && !is_int($lastVersion)) {
                throw new DomainException('The market policy version sequence could not be locked.');
            }
            $versionNumber = (int) $lastVersion + 1;
            $this->pdo->prepare(
                'UPDATE market_service_policy_sequences SET last_version = :version, updated_at = :updated
                 WHERE jurisdiction_id = :jurisdiction AND service_code = :service'
            )->execute([
                'version' => $versionNumber,
                'updated' => gmdate('Y-m-d H:i:s', $now),
                'jurisdiction' => $jurisdictionId,
                'service' => $serviceCode,
            ]);

            $versionId = self::uuid();
            $createdAt = gmdate('Y-m-d H:i:s', $now);
            $reviewedAt = $legalReviewedAt === null ? null : gmdate('Y-m-d H:i:s', $legalReviewedAt);
            $evidenceExpires = $legalEvidenceExpiresAt === null ? null : gmdate('Y-m-d H:i:s', $legalEvidenceExpiresAt);
            $effectiveFromDate = gmdate('Y-m-d H:i:s', $effectiveFrom);
            $effectiveUntilDate = $effectiveUntil === null ? null : gmdate('Y-m-d H:i:s', $effectiveUntil);
            $integrity = $this->auditLedger->signPolicySnapshot([
                'id' => $versionId,
                'jurisdiction_id' => $jurisdictionId,
                'service_code' => $serviceCode,
                'version_number' => $versionNumber,
                'schema_version' => (int) $schemaVersion,
                'enabled' => $enabled ? 1 : 0,
                'policy_payload' => $policyPayload,
                'legal_evidence_reference' => $legalEvidenceReference,
                'legal_reviewed_by' => $legalReviewedBy,
                'legal_reviewed_at' => $reviewedAt,
                'legal_evidence_expires_at' => $evidenceExpires,
                'effective_from' => $effectiveFromDate,
                'effective_until' => $effectiveUntilDate,
                'created_by' => $actor->userId,
                'created_at' => $createdAt,
            ]);
            $this->pdo->prepare(
                'INSERT INTO market_service_policy_versions
                 (id, jurisdiction_id, service_code, version_number, schema_version, enabled,
                  policy_payload_json, legal_evidence_reference, legal_reviewed_by, legal_reviewed_at,
                  legal_evidence_expires_at, snapshot_hash, snapshot_hmac,
                  effective_from, effective_until, created_by, created_at)
                 VALUES
                 (:id, :jurisdiction, :service, :version, :schema, :enabled,
                  :payload, :evidence, :reviewer, :reviewed_at, :evidence_expires,
                  :snapshot_hash, :snapshot_hmac, :effective_from, :effective_until, :creator, :created_at)'
            )->execute([
                'id' => $versionId,
                'jurisdiction' => $jurisdictionId,
                'service' => $serviceCode,
                'version' => $versionNumber,
                'schema' => (int) $schemaVersion,
                'enabled' => $enabled ? 1 : 0,
                'payload' => $payloadJson,
                'evidence' => $legalEvidenceReference,
                'reviewer' => $legalReviewedBy,
                'reviewed_at' => $reviewedAt,
                'evidence_expires' => $evidenceExpires,
                'snapshot_hash' => $integrity['snapshot_hash'],
                'snapshot_hmac' => $integrity['snapshot_hmac'],
                'effective_from' => $effectiveFromDate,
                'effective_until' => $effectiveUntilDate,
                'creator' => $actor->userId,
                'created_at' => $createdAt,
            ]);
            $this->pdo->prepare(
                "INSERT INTO market_service_policy_workflow
                 (policy_version_id, state, updated_at) VALUES (:version, 'DRAFT', :updated)"
            )->execute(['version' => $versionId, 'updated' => gmdate('Y-m-d H:i:s', $now)]);
            $this->recordEvent(
                $versionId,
                $jurisdictionId,
                $serviceCode,
                'DRAFT_CREATED',
                null,
                'DRAFT',
                $actor->userId,
                'Policy draft created.',
                $now
            );
            $this->pdo->commit();
            return $versionId;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function submitForApproval(string $sessionToken, string $policyVersionId, int $now): bool
    {
        $actor = $this->requireActor($sessionToken, 'market.policy.manage', $now);
        $this->pdo->beginTransaction();
        try {
            $row = $this->versionForUpdate($policyVersionId);
            if (!is_array($row) || !$this->auditLedger->verifyPolicySnapshot($row)
                || $row['workflow_state'] !== 'DRAFT'
                || $row['jurisdiction_status'] !== 'ACTIVE'
                || (int) $row['service_active'] !== 1
                || (int) $row['schema_version'] !== (int) $row['service_schema_version']) {
                throw new DomainException('Only a current draft for an active jurisdiction and service can be submitted.');
            }
            $payload = json_decode((string) $row['policy_payload_json'], true);
            if (!is_array($payload)
                || !MarketPolicyPayloadValidator::isValid((string) $row['service_code'], (bool) $row['enabled'], $payload, (int) $row['schema_version'])) {
                throw new DomainException('The policy payload does not satisfy the service-specific approval schema.');
            }
            $submit = $this->pdo->prepare(
                "UPDATE market_service_policy_workflow
                 SET state = 'REVIEW_PENDING', submitted_by = :actor, submitted_at = :submitted, updated_at = :updated
                 WHERE policy_version_id = :version AND state = 'DRAFT'"
            );
            $submit->execute([
                'actor' => $actor->userId,
                'submitted' => gmdate('Y-m-d H:i:s', $now),
                'updated' => gmdate('Y-m-d H:i:s', $now),
                'version' => $policyVersionId,
            ]);
            if ($submit->rowCount() !== 1) {
                throw new DomainException('The policy submission did not complete.');
            }
            $this->recordEvent(
                $policyVersionId,
                (string) $row['jurisdiction_id'],
                (string) $row['service_code'],
                'SUBMITTED_FOR_APPROVAL',
                'DRAFT',
                'REVIEW_PENDING',
                $actor->userId,
                'Policy submitted for independent approval.',
                $now
            );
            $this->pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function approve(string $sessionToken, string $policyVersionId, string $reason, int $now): bool
    {
        $actor = $this->requireActor($sessionToken, 'market.policy.approve', $now);
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 512) {
            throw new DomainException('An approval reason is required.');
        }

        $this->pdo->beginTransaction();
        try {
            $row = $this->versionForUpdate($policyVersionId);
            if (!is_array($row) || !$this->auditLedger->verifyPolicySnapshot($row)
                || $row['workflow_state'] !== 'REVIEW_PENDING'
                || $row['jurisdiction_status'] !== 'ACTIVE'
                || (int) $row['service_active'] !== 1
                || (int) $row['schema_version'] !== (int) $row['service_schema_version']) {
                throw new DomainException('Only a current submission for an active jurisdiction and service can be approved.');
            }
            if (hash_equals((string) $row['created_by'], $actor->userId)) {
                throw new DomainException('A policy creator cannot approve their own policy.');
            }
            if (!is_string($row['legal_evidence_reference']) || trim($row['legal_evidence_reference']) === ''
                || !is_string($row['legal_reviewed_by']) || trim($row['legal_reviewed_by']) === ''
                || $row['legal_reviewed_at'] === null || $row['legal_evidence_expires_at'] === null
                || (string) $row['legal_evidence_expires_at'] <= gmdate('Y-m-d H:i:s', $now)) {
                throw new DomainException('Current jurisdiction-specific legal evidence is required before approval.');
            }
            if ($row['legal_reviewed_at'] === null
                || (string) $row['legal_reviewed_at'] > gmdate('Y-m-d H:i:s', $now)
                || (string) $row['legal_reviewed_at'] > (string) $row['effective_from']
                || (string) $row['legal_evidence_expires_at'] <= (string) $row['effective_from']
                || ($row['effective_until'] !== null
                    && ((string) $row['effective_until'] <= gmdate('Y-m-d H:i:s', $now)
                        || (string) $row['legal_evidence_expires_at'] < (string) $row['effective_until']))) {
                throw new DomainException('The policy effective window or legal review timestamp is not valid for approval.');
            }
            $payload = json_decode((string) $row['policy_payload_json'], true);
            if (!is_array($payload)
                || !MarketPolicyPayloadValidator::isValid((string) $row['service_code'], (bool) $row['enabled'], $payload, (int) $row['schema_version'])) {
                throw new DomainException('The policy payload does not satisfy the service-specific approval schema.');
            }

            $current = $this->pdo->prepare(
                'SELECT c.policy_version_id, c.state, w.state AS workflow_state
                 FROM market_service_policy_current c
                 INNER JOIN market_service_policy_workflow w ON w.policy_version_id = c.policy_version_id
                 WHERE c.jurisdiction_id = :jurisdiction AND c.service_code = :service FOR UPDATE'
            );
            $current->execute(['jurisdiction' => $row['jurisdiction_id'], 'service' => $row['service_code']]);
            $old = $current->fetch(PDO::FETCH_ASSOC);
            if (is_array($old) && !hash_equals((string) $old['policy_version_id'], $policyVersionId)) {
                $this->pdo->prepare(
                    "UPDATE market_service_policy_workflow
                     SET state = 'SUPERSEDED', last_reason = :reason, updated_at = :updated
                     WHERE policy_version_id = :version"
                )->execute([
                    'reason' => 'Replaced by a newly approved policy version.',
                    'updated' => gmdate('Y-m-d H:i:s', $now),
                    'version' => $old['policy_version_id'],
                ]);
                $this->recordEvent(
                    (string) $old['policy_version_id'],
                    (string) $row['jurisdiction_id'],
                    (string) $row['service_code'],
                    'SUPERSEDED',
                    (string) $old['state'],
                    'SUPERSEDED',
                    $actor->userId,
                    'Replaced by a newly approved policy version.',
                    $now
                );
            }

            $this->pdo->prepare(
                "UPDATE market_service_policy_workflow
                 SET state = 'APPROVED', approved_by = :actor, approved_at = :approved,
                     last_reason = :reason, updated_at = :updated
                 WHERE policy_version_id = :version AND state = 'REVIEW_PENDING'"
            )->execute([
                'actor' => $actor->userId,
                'approved' => gmdate('Y-m-d H:i:s', $now),
                'reason' => $reason,
                'updated' => gmdate('Y-m-d H:i:s', $now),
                'version' => $policyVersionId,
            ]);
            $this->pdo->prepare(
                'INSERT INTO market_service_policy_current
                 (jurisdiction_id, service_code, policy_version_id, state, changed_by, changed_at, reason)
                 VALUES (:jurisdiction, :service, :version, \'APPROVED\', :actor, :changed, :reason)
                 ON DUPLICATE KEY UPDATE policy_version_id = VALUES(policy_version_id),
                    state = \'APPROVED\', changed_by = VALUES(changed_by),
                    changed_at = VALUES(changed_at), reason = VALUES(reason)'
            )->execute([
                'jurisdiction' => $row['jurisdiction_id'],
                'service' => $row['service_code'],
                'version' => $policyVersionId,
                'actor' => $actor->userId,
                'changed' => gmdate('Y-m-d H:i:s', $now),
                'reason' => $reason,
            ]);
            $this->recordEvent(
                $policyVersionId,
                (string) $row['jurisdiction_id'],
                (string) $row['service_code'],
                'APPROVED',
                'REVIEW_PENDING',
                'APPROVED',
                $actor->userId,
                $reason,
                $now
            );
            $this->pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function suspend(string $sessionToken, string $jurisdictionCode, string $serviceCode, string $reason, int $now): bool
    {
        $actor = $this->requireActor($sessionToken, 'market.policy.suspend', $now);
        $jurisdictionCode = $this->normalizeJurisdictionCode($jurisdictionCode);
        $serviceCode = strtoupper($serviceCode);
        $reason = trim($reason);
        if (!MarketServiceCode::isKnown($serviceCode) || $reason === '' || strlen($reason) > 512) {
            throw new DomainException('A valid service and suspension reason are required.');
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT c.policy_version_id, c.state, j.id AS jurisdiction_id
                 FROM market_service_policy_current c
                 INNER JOIN jurisdictions j ON j.id = c.jurisdiction_id
                 WHERE j.jurisdiction_code = :jurisdiction AND c.service_code = :service
                 LIMIT 1 FOR UPDATE'
            );
            $query->execute(['jurisdiction' => $jurisdictionCode, 'service' => $serviceCode]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['state'] !== 'APPROVED') {
                throw new DomainException('No approved policy is available to suspend.');
            }
            $this->pdo->prepare(
                "UPDATE market_service_policy_current
                 SET state = 'SUSPENDED', changed_by = :actor, changed_at = :changed, reason = :reason
                 WHERE jurisdiction_id = :jurisdiction AND service_code = :service"
            )->execute([
                'actor' => $actor->userId,
                'changed' => gmdate('Y-m-d H:i:s', $now),
                'reason' => $reason,
                'jurisdiction' => $row['jurisdiction_id'],
                'service' => $serviceCode,
            ]);
            $this->pdo->prepare(
                "UPDATE market_service_policy_workflow
                 SET state = 'SUSPENDED', suspended_by = :actor, suspended_at = :suspended,
                     last_reason = :reason, updated_at = :updated
                 WHERE policy_version_id = :version AND state = 'APPROVED'"
            )->execute([
                'actor' => $actor->userId,
                'suspended' => gmdate('Y-m-d H:i:s', $now),
                'reason' => $reason,
                'updated' => gmdate('Y-m-d H:i:s', $now),
                'version' => $row['policy_version_id'],
            ]);
            $this->recordEvent(
                (string) $row['policy_version_id'],
                (string) $row['jurisdiction_id'],
                $serviceCode,
                'SUSPENDED',
                'APPROVED',
                'SUSPENDED',
                $actor->userId,
                $reason,
                $now
            );
            $this->pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function expireDue(int $now, int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new DomainException('Policy expiry batch size is invalid.');
        }
        $query = $this->pdo->prepare(
            "SELECT c.jurisdiction_id, c.service_code, c.policy_version_id, v.effective_until,
                    v.legal_evidence_expires_at
             FROM market_service_policy_current c
             INNER JOIN market_service_policy_versions v
               ON v.id = c.policy_version_id
              AND v.jurisdiction_id = c.jurisdiction_id
              AND v.service_code = c.service_code
             WHERE c.state = 'APPROVED'
               AND ((v.effective_until IS NOT NULL AND v.effective_until <= :now_window)
                 OR v.legal_evidence_expires_at <= :now_evidence)
             ORDER BY c.changed_at ASC LIMIT :limit"
        );
        $nowDate = gmdate('Y-m-d H:i:s', $now);
        $query->bindValue('now_window', $nowDate);
        $query->bindValue('now_evidence', $nowDate);
        $query->bindValue('limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $count = 0;
        foreach ($rows as $row) {
            $this->pdo->beginTransaction();
            try {
                $lock = $this->pdo->prepare(
                    "SELECT state, policy_version_id FROM market_service_policy_current
                     WHERE jurisdiction_id = :jurisdiction AND service_code = :service FOR UPDATE"
                );
                $lock->execute(['jurisdiction' => $row['jurisdiction_id'], 'service' => $row['service_code']]);
                $lockedCurrent = $lock->fetch(PDO::FETCH_ASSOC);
                if (!is_array($lockedCurrent) || $lockedCurrent['state'] !== 'APPROVED'
                    || !hash_equals((string) $row['policy_version_id'], (string) $lockedCurrent['policy_version_id'])) {
                    $this->pdo->rollBack();
                    continue;
                }
                $this->pdo->prepare(
                    "UPDATE market_service_policy_current
                     SET state = 'EXPIRED', changed_by = :actor, changed_at = :changed,
                         reason = 'Policy or legal evidence expired'
                     WHERE jurisdiction_id = :jurisdiction AND service_code = :service"
                )->execute([
                    'actor' => self::SYSTEM_ACTOR_ID,
                    'changed' => $nowDate,
                    'jurisdiction' => $row['jurisdiction_id'],
                    'service' => $row['service_code'],
                ]);
                $this->pdo->prepare(
                    "UPDATE market_service_policy_workflow
                     SET state = 'EXPIRED', last_reason = 'Policy or legal evidence expired', updated_at = :updated
                     WHERE policy_version_id = :version AND state = 'APPROVED'"
                )->execute(['updated' => $nowDate, 'version' => $row['policy_version_id']]);
                $this->recordEvent(
                    (string) $row['policy_version_id'],
                    (string) $row['jurisdiction_id'],
                    (string) $row['service_code'],
                    'EXPIRED',
                    'APPROVED',
                    'EXPIRED',
                    self::SYSTEM_ACTOR_ID,
                    'Policy or legal evidence expired.',
                    $now
                );
                $this->pdo->commit();
                $count++;
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }
        }
        return $count;
    }

    private function requireActor(string $sessionToken, string $permission, int $now): SessionIdentity
    {
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null || $identity->authLevel < 2
            || !$this->authorization->allows($identity->userId, $permission, [], $identity->authLevel)) {
            throw new DomainException('A privileged MFA session with the required market permission is required.');
        }
        return $identity;
    }

    /** @return array<string, mixed>|null */
    private function versionForUpdate(string $policyVersionId): ?array
    {
        $query = $this->pdo->prepare(
            'SELECT v.id, v.jurisdiction_id, v.service_code, v.version_number, v.schema_version, v.enabled,
                    v.policy_payload_json, v.legal_evidence_reference, v.legal_reviewed_by, v.legal_reviewed_at,
                    v.legal_evidence_expires_at, v.snapshot_hash, v.snapshot_hmac,
                    v.effective_from, v.effective_until, v.created_by, v.created_at,
                    w.state AS workflow_state, w.submitted_by,
                    j.status AS jurisdiction_status, s.is_active AS service_active,
                    s.policy_schema_version AS service_schema_version
             FROM market_service_policy_versions v
             INNER JOIN market_service_policy_workflow w ON w.policy_version_id = v.id
             INNER JOIN jurisdictions j ON j.id = v.jurisdiction_id
             INNER JOIN market_service_catalog s ON s.service_code = v.service_code
             WHERE v.id = :id LIMIT 1 FOR UPDATE'
        );
        $query->execute(['id' => $policyVersionId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function recordEvent(
        string $versionId,
        string $jurisdictionId,
        string $serviceCode,
        string $eventCode,
        ?string $fromState,
        string $toState,
        string $actorUserId,
        string $reason,
        int $now
    ): void {
        $this->auditLedger->append(
            $jurisdictionId,
            $serviceCode,
            $versionId,
            $eventCode,
            $fromState,
            $toState,
            $actorUserId,
            $reason,
            $now
        );
    }

    private function normalizeJurisdictionCode(string $code): string
    {
        $code = strtoupper($code);
        if ($code === '' || $code !== trim($code) || strlen($code) > 32
            || !preg_match('/^[A-Z0-9-]+$/D', $code)) {
            throw new DomainException('The jurisdiction code is invalid.');
        }
        return $code;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
