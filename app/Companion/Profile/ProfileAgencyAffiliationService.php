<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class ProfileAgencyAffiliationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /** @param list<string> $requestedScope */
    public function invite(
        string $ownerSessionToken,
        string $profileId,
        string $agencyUserId,
        array $requestedScope = ['profile.read'],
        ?int $now = null,
    ): ?string {
        $allowed = ['profile.read', 'profile.media.read'];
        $scope = array_values(array_unique(array_intersect($requestedScope, $allowed)));
        $now ??= time();
        $owner = $this->sessions->authenticate($ownerSessionToken, $now);
        if ($owner === null || $scope === [] || !$this->authorization->allows(
            $owner->userId,
            'profile.manage',
            ['owner_id' => $owner->userId],
            $owner->authLevel
        )) {
            return null;
        }

        $profile = $this->pdo->prepare(
            'SELECT id FROM companion_profiles WHERE id=:profile AND owner_user_id=:owner'
        );
        $profile->execute(['profile' => $profileId, 'owner' => $owner->userId]);
        if (!is_string($profile->fetchColumn())) {
            return null;
        }
        $agency = $this->pdo->prepare(
            "SELECT u.id FROM users u
             INNER JOIN user_roles ur ON ur.user_id=u.id AND ur.scope_type='global'
             INNER JOIN roles r ON r.id=ur.role_id AND r.role_slug = 'agency_manager'
             WHERE u.id=:agency AND u.status='ACTIVE' AND u.email_verified_at IS NOT NULL LIMIT 1"
        );
        $agency->execute(['agency' => $agencyUserId]);
        if (!is_string($agency->fetchColumn())) {
            return null;
        }

        $id = self::uuid();
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(
                "INSERT INTO companion_agency_affiliations
                    (id, profile_id, agency_user_id, status, scope_json, created_by, created_at, updated_at)
                 VALUES (:id, :profile, :agency, 'PENDING', :scope, :actor, :created, :updated)"
            );
            $insert->execute([
                'id' => $id,
                'profile' => $profileId,
                'agency' => $agencyUserId,
                'scope' => json_encode($scope, JSON_THROW_ON_ERROR),
                'actor' => $owner->userId,
                'created' => $timestamp,
                'updated' => $timestamp,
            ]);
            $this->event($id, $owner->userId, 'INVITED', 'OWNER_INVITATION', $timestamp);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function accept(string $agencySessionToken, string $affiliationId, ?int $now = null): bool
    {
        $now ??= time();
        $agency = $this->sessions->authenticate($agencySessionToken, $now);
        if ($agency === null || !$this->authorization->allows(
            $agency->userId,
            'agency.operations.manage',
            [],
            $agency->authLevel
        )) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT agency_user_id, status FROM companion_agency_affiliations WHERE id=:id FOR UPDATE'
            );
            $query->execute(['id' => $affiliationId]);
            $row = $query->fetch();
            if (!is_array($row) || $row['agency_user_id'] !== $agency->userId || $row['status'] !== 'PENDING') {
                $this->pdo->rollBack();
                return false;
            }
            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE companion_agency_affiliations SET status='ACTIVE', starts_at=:starts, updated_at=:updated
                 WHERE id=:id AND status='PENDING'"
            );
            $update->execute(['starts' => $timestamp, 'updated' => $timestamp, 'id' => $affiliationId]);
            $this->event($affiliationId, $agency->userId, 'ACCEPTED', 'AGENCY_ACCEPTED', $timestamp);
            $this->pdo->commit();
            return $update->rowCount() === 1;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function revoke(string $sessionToken, string $affiliationId, string $reasonCode, ?int $now = null): bool
    {
        if (preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            return false;
        }
        $now ??= time();
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT a.profile_id, a.agency_user_id, a.status, p.owner_user_id
                 FROM companion_agency_affiliations a
                 INNER JOIN companion_profiles p ON p.id=a.profile_id
                 WHERE a.id=:id FOR UPDATE'
            );
            $query->execute(['id' => $affiliationId]);
            $row = $query->fetch();
            if (!is_array($row) || !in_array($row['status'], ['PENDING', 'ACTIVE'], true)) {
                $this->pdo->rollBack();
                return false;
            }

            $isOwner = $actor->userId === $row['owner_user_id']
                && $this->authorization->allows($actor->userId, 'profile.manage', ['owner_id' => $actor->userId], $actor->authLevel);
            $isAgency = $actor->userId === $row['agency_user_id']
                && $this->authorization->allows($actor->userId, 'agency.operations.manage', [], $actor->authLevel);
            if (!$isOwner && !$isAgency) {
                $this->pdo->rollBack();
                return false;
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE companion_agency_affiliations SET status='REVOKED', ends_at=:ended, updated_at=:updated
                 WHERE id=:id AND status IN ('PENDING', 'ACTIVE')"
            );
            $update->execute(['ended' => $timestamp, 'updated' => $timestamp, 'id' => $affiliationId]);
            $this->event($affiliationId, $actor->userId, 'REVOKED', $reasonCode, $timestamp);
            $this->pdo->commit();
            return $update->rowCount() === 1;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function canReadProfile(string $agencySessionToken, string $profileId, bool $media = false, ?int $now = null): bool
    {
        $now ??= time();
        $agency = $this->sessions->authenticate($agencySessionToken, $now);
        if ($agency === null || !$this->authorization->allows(
            $agency->userId,
            'agency.operations.read',
            [],
            $agency->authLevel
        )) {
            return false;
        }
        $scope = $media ? 'profile.media.read' : 'profile.read';
        $query = $this->pdo->prepare(
            "SELECT COUNT(*) FROM companion_agency_affiliations
             WHERE profile_id=:profile AND agency_user_id=:agency AND status='ACTIVE'
               AND (starts_at IS NULL OR starts_at <= :starts)
               AND (ends_at IS NULL OR ends_at > :ends)
               AND JSON_CONTAINS(scope_json, JSON_QUOTE(:scope))"
        );
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $query->execute([
            'profile' => $profileId,
            'agency' => $agency->userId,
            'starts' => $timestamp,
            'ends' => $timestamp,
            'scope' => $scope,
        ]);
        return (int) $query->fetchColumn() > 0;
    }

    private function event(string $affiliationId, string $actorId, string $type, string $reason, string $timestamp): void
    {
        $event = $this->pdo->prepare(
            'INSERT INTO companion_agency_affiliation_events
                (affiliation_id, actor_user_id, event_type, reason_code, created_at)
             VALUES (:affiliation, :actor, :type, :reason, :created)'
        );
        $event->execute([
            'affiliation' => $affiliationId,
            'actor' => $actorId,
            'type' => $type,
            'reason' => $reason,
            'created' => $timestamp,
        ]);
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
