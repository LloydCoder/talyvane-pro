<?php

declare(strict_types=1);

namespace Talyvane\Jurisdiction;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionIdentity;
use Talyvane\Identity\Session\SessionService;

final class JurisdictionPolicyLifecycleService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function adminList(string $sessionToken, ?int $now = null): array
    {
        $now ??= time();
        $this->requireActor($sessionToken, 'jurisdiction.policy.manage', $now);
        $query = $this->pdo->query(
            'SELECT id,jurisdiction_code,jurisdiction_level,service_code,policy_version,status,
                    effective_from,effective_until,legal_evidence_reference,evidence_expires_at,approval_reason,created_by,approved_by,
                    created_at,submitted_at,approved_at,suspended_at,superseded_at
             FROM jurisdiction_service_policies ORDER BY created_at DESC,id DESC LIMIT 100'
        );
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createDraft(
        string $sessionToken,
        string $jurisdictionCode,
        string $jurisdictionLevel,
        string $serviceCode,
        string $effectiveFrom,
        ?string $effectiveUntil,
        string $evidenceReference,
        string $evidenceExpiresAt,
        string $reason,
        ?int $now = null,
    ): string {
        $now ??= time();
        $jurisdictionCode = strtoupper(trim($jurisdictionCode));
        $serviceCode = strtoupper(trim($serviceCode));
        $expectedLevel = str_contains($jurisdictionCode, '-') ? 'SUBDIVISION' : 'COUNTRY';
        if (!JurisdictionPolicyService::validJurisdictionCode($jurisdictionCode)
            || !JurisdictionPolicyService::validServiceCode($serviceCode)
            || $jurisdictionLevel !== $expectedLevel
            || !JurisdictionPolicyService::isKnownActiveJurisdiction($this->pdo, $jurisdictionCode)) {
            throw new DomainException('The exact jurisdiction and service scope is invalid or absent from active reference data.');
        }
        $starts = self::parseUtc($effectiveFrom);
        $ends = $effectiveUntil === null ? null : self::parseUtc($effectiveUntil);
        $evidenceExpiry = self::parseUtc($evidenceExpiresAt);
        if (($ends !== null && $ends <= $starts) || $evidenceExpiry <= $starts
            || trim($evidenceReference) === '' || strlen($evidenceReference) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $evidenceReference) === 1
            || trim($reason) === '' || strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new DomainException('Policy evidence, effective window or reason is invalid.');
        }

        return $this->withScopeLock($jurisdictionCode, $serviceCode, function () use (
            $sessionToken, $jurisdictionCode, $jurisdictionLevel, $serviceCode,
            $effectiveFrom, $effectiveUntil, $evidenceReference, $evidenceExpiresAt,
            $reason, $now
        ): string {
            return $this->withinTransaction(function () use (
                $sessionToken, $jurisdictionCode, $jurisdictionLevel, $serviceCode,
                $effectiveFrom, $effectiveUntil, $evidenceReference, $evidenceExpiresAt,
                $reason, $now
            ): string {
                $actor = $this->requireActor($sessionToken, 'jurisdiction.policy.manage', $now);
                $versionQuery = $this->pdo->prepare(
                    'SELECT COALESCE(MAX(policy_version), 0) + 1
                     FROM jurisdiction_service_policies
                     WHERE jurisdiction_code = :jurisdiction AND service_code = :service'
                );
                $versionQuery->execute(['jurisdiction' => $jurisdictionCode, 'service' => $serviceCode]);
                $version = (int) $versionQuery->fetchColumn();
                if ($version < 1) {
                    throw new DomainException('Could not allocate a policy version.');
                }

                $id = self::uuid();
                $date = gmdate('Y-m-d H:i:s', $now);
                $insert = $this->pdo->prepare(
                    "INSERT INTO jurisdiction_service_policies
                     (id, jurisdiction_code, jurisdiction_level, service_code, policy_version, status,
                      effective_from, effective_until, legal_evidence_reference, evidence_expires_at,
                      created_by, created_at)
                     VALUES (:id, :jurisdiction, :level, :service, :version, 'DRAFT',
                             :starts, :ends, :evidence, :evidence_expires, :creator, :created)"
                );
                $insert->execute([
                    'id' => $id, 'jurisdiction' => $jurisdictionCode, 'level' => $jurisdictionLevel,
                    'service' => $serviceCode, 'version' => $version, 'starts' => $effectiveFrom,
                    'ends' => $effectiveUntil, 'evidence' => trim($evidenceReference),
                    'evidence_expires' => $evidenceExpiresAt, 'creator' => $actor->userId, 'created' => $date,
                ]);
                $this->appendEvent($id, $version, 'DRAFT_CREATED', $actor->userId, trim($reason), $date);
                return $id;
            });
        });
    }

    public function submitForReview(string $sessionToken, string $policyId, string $reason, ?int $now = null): void
    {
        $now ??= time();
        $this->assertReason($reason);
        $this->withinTransaction(function () use ($sessionToken, $policyId, $reason, $now): void {
            $actor = $this->requireActor($sessionToken, 'jurisdiction.policy.manage', $now);
            $row = $this->lockPolicy($policyId);
            if ($row['status'] !== 'DRAFT' || !hash_equals((string) $row['created_by'], $actor->userId)) {
                throw new DomainException('Only the policy creator may submit a draft for independent review.');
            }
            $date = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE jurisdiction_service_policies SET status = 'PENDING_REVIEW', submitted_at = :submitted
                 WHERE id = :id AND status = 'DRAFT'"
            );
            $update->execute(['submitted' => $date, 'id' => $policyId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Policy submission lost a concurrent state transition.');
            }
            $this->appendEvent($policyId, (int) $row['policy_version'], 'SUBMITTED_FOR_REVIEW', $actor->userId, trim($reason), $date);
        });
    }

    public function approve(string $sessionToken, string $policyId, string $reason, ?int $now = null): void
    {
        $now ??= time();
        $this->assertReason($reason);
        $this->withPolicyScopeLock($policyId, function () use ($sessionToken, $policyId, $reason, $now): void {
            $this->withinTransaction(function () use ($sessionToken, $policyId, $reason, $now): void {
                $actor = $this->requireActor($sessionToken, 'jurisdiction.policy.approve', $now);
            $row = $this->lockPolicy($policyId);
            if ($row['status'] !== 'PENDING_REVIEW'
                || !is_string($row['created_by'])
                || hash_equals((string) $row['created_by'], $actor->userId)) {
                throw new DomainException('Approval requires a different authorized reviewer and a pending policy.');
            }
            $starts = self::parseUtc((string) $row['effective_from']);
            $ends = $row['effective_until'] === null ? null : self::parseUtc((string) $row['effective_until']);
            $evidenceExpiry = self::parseUtc((string) $row['evidence_expires_at']);
            if ($evidenceExpiry <= $starts || ($ends !== null && $ends <= $starts)
                || $evidenceExpiry->getTimestamp() <= $now) {
                throw new DomainException('Policy evidence is expired or does not cover the effective window.');
            }

            $date = gmdate('Y-m-d H:i:s', $now);
            $oldPolicies = $this->pdo->prepare(
                "SELECT id, policy_version FROM jurisdiction_service_policies
                 WHERE jurisdiction_code = :jurisdiction AND service_code = :service
                   AND status = 'APPROVED' AND id <> :id FOR UPDATE"
            );
            $oldPolicies->execute([
                'jurisdiction' => $row['jurisdiction_code'],
                'service' => $row['service_code'],
                'id' => $policyId,
            ]);
            foreach ($oldPolicies->fetchAll(PDO::FETCH_ASSOC) as $old) {
                $supersede = $this->pdo->prepare(
                    "UPDATE jurisdiction_service_policies SET status = 'SUPERSEDED', superseded_at = :at
                     WHERE id = :id AND status = 'APPROVED'"
                );
                $supersede->execute(['at' => $date, 'id' => $old['id']]);
                if ($supersede->rowCount() === 1) {
                    $this->appendEvent((string) $old['id'], (int) $old['policy_version'], 'SUPERSEDED', $actor->userId, 'Replaced by policy ' . $policyId, $date);
                }
            }

            $update = $this->pdo->prepare(
                "UPDATE jurisdiction_service_policies
                 SET status = 'APPROVED', approved_by = :approver, approved_at = :approved,
                     approval_reason = :reason
                 WHERE id = :id AND status = 'PENDING_REVIEW'"
            );
            $update->execute(['approver' => $actor->userId, 'approved' => $date, 'reason' => trim($reason), 'id' => $policyId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Policy approval lost a concurrent state transition.');
            }
                $this->appendEvent($policyId, (int) $row['policy_version'], 'APPROVED', $actor->userId, trim($reason), $date);
            });
        });
    }

    public function suspend(string $sessionToken, string $policyId, string $reason, ?int $now = null): void
    {
        $now ??= time();
        $this->assertReason($reason);
        $this->withPolicyScopeLock($policyId, function () use ($sessionToken, $policyId, $reason, $now): void {
            $this->withinTransaction(function () use ($sessionToken, $policyId, $reason, $now): void {
                $actor = $this->requireActor($sessionToken, 'jurisdiction.policy.suspend', $now);
            $row = $this->lockPolicy($policyId);
            if ($row['status'] !== 'APPROVED') {
                throw new DomainException('Only an approved policy can be suspended.');
            }
            $date = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE jurisdiction_service_policies SET status = 'SUSPENDED', suspended_at = :at
                 WHERE id = :id AND status = 'APPROVED'"
            );
            $update->execute(['at' => $date, 'id' => $policyId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Policy suspension lost a concurrent state transition.');
            }
                $this->appendEvent($policyId, (int) $row['policy_version'], 'SUSPENDED', $actor->userId, trim($reason), $date);
            });
        });
    }

    public function expire(string $sessionToken, string $policyId, string $reason, ?int $now = null): void
    {
        $now ??= time();
        $this->assertReason($reason);
        $this->withPolicyScopeLock($policyId, function () use ($sessionToken, $policyId, $reason, $now): void {
            $this->withinTransaction(function () use ($sessionToken, $policyId, $reason, $now): void {
                $actor = $this->requireActor($sessionToken, 'jurisdiction.policy.manage', $now);
                $row = $this->lockPolicy($policyId);
                if ($row['status'] !== 'APPROVED') {
                    throw new DomainException('Only an approved policy can be expired.');
                }
                $ends = $row['effective_until'] === null ? null : self::parseUtc((string) $row['effective_until']);
                $evidenceExpiry = self::parseUtc((string) $row['evidence_expires_at']);
                if (($ends === null || $ends->getTimestamp() > $now)
                    && $evidenceExpiry->getTimestamp() > $now) {
                    throw new DomainException('A policy cannot be marked expired before its effective window or legal evidence expires.');
                }
                $date = gmdate('Y-m-d H:i:s', $now);
                $update = $this->pdo->prepare(
                    "UPDATE jurisdiction_service_policies SET status='EXPIRED'
                     WHERE id=:id AND status='APPROVED'"
                );
                $update->execute(['id' => $policyId]);
                if ($update->rowCount() !== 1) {
                    throw new DomainException('Policy expiry lost a concurrent state transition.');
                }
                $this->appendEvent($policyId, (int) $row['policy_version'], 'EXPIRED', $actor->userId, trim($reason), $date);
            });
        });
    }

    private function withPolicyScopeLock(string $policyId, callable $operation): mixed
    {
        $query = $this->pdo->prepare(
            'SELECT jurisdiction_code, service_code FROM jurisdiction_service_policies WHERE id = :id LIMIT 1'
        );
        $query->execute(['id' => $policyId]);
        $scope = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($scope)) {
            throw new DomainException('Jurisdiction policy was not found.');
        }
        return $this->withScopeLock((string) $scope['jurisdiction_code'], (string) $scope['service_code'], $operation);
    }

    private function withScopeLock(string $jurisdictionCode, string $serviceCode, callable $operation): mixed
    {
        $lockName = 'jurisdiction:' . substr(hash('sha256', $jurisdictionCode . '|' . $serviceCode), 0, 51);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
        $lock->execute(['lock_name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new DomainException('Could not acquire the policy scope lock.');
        }
        try {
            return $operation();
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }
    }

    private function requireActor(string $sessionToken, string $permission, int $now): SessionIdentity
    {
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || $actor->authLevel < 2 || $actor->createdAt < $now - 300
            || !$this->authorization->allows($actor->userId, $permission, [], $actor->authLevel)) {
            throw new DomainException('An active MFA-authenticated administrator with the required permission is required.');
        }
        return $actor;
    }

    /** @return array<string, mixed> */
    private function lockPolicy(string $policyId): array
    {
        $query = $this->pdo->prepare(
            'SELECT * FROM jurisdiction_service_policies WHERE id = :id LIMIT 1 FOR UPDATE'
        );
        $query->execute(['id' => $policyId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new DomainException('Jurisdiction policy was not found.');
        }
        return $row;
    }

    private function appendEvent(string $policyId, int $version, string $event, string $actorId, string $reason, string $date): void
    {
        $sequence = $this->pdo->prepare(
            'SELECT COALESCE(MAX(event_sequence), 0) + 1
             FROM jurisdiction_policy_events WHERE policy_id = :policy_id'
        );
        $sequence->execute(['policy_id' => $policyId]);
        $insert = $this->pdo->prepare(
            'INSERT INTO jurisdiction_policy_events
             (policy_id, event_sequence, event_code, actor_user_id, reason, policy_version, created_at)
             VALUES (:policy, :sequence, :event, :actor, :reason, :version, :created)'
        );
        $insert->execute([
            'policy' => $policyId, 'sequence' => (int) $sequence->fetchColumn(),
            'event' => $event, 'actor' => $actorId, 'reason' => $reason,
            'version' => $version, 'created' => $date,
        ]);
    }

    private function withinTransaction(callable $operation): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function parseUtc(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date instanceof DateTimeImmutable || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d H:i:s') !== $value) {
            throw new DomainException('Dates must use strict UTC YYYY-MM-DD HH:MM:SS format.');
        }
        return $date;
    }

    private function assertReason(string $reason): void
    {
        if (trim($reason) === '' || strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new DomainException('A bounded, non-empty audit reason is required.');
        }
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
