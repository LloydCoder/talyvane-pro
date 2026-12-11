<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class ProfileBadgeService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function assign(
        string $adminSessionToken,
        string $profileId,
        string $badgeKey,
        string $reasonCode,
        ?string $expiresAt = null,
        ?int $now = null,
    ): bool {
        if (!in_array($badgeKey, ['EDITOR_PICK', 'VIP'], true)
            || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            return false;
        }
        $now ??= time();
        $expiry = null;
        if ($expiresAt !== null) {
            $parsed = strtotime($expiresAt . ' UTC');
            if ($parsed === false || $parsed <= $now) {
                return false;
            }
            $expiry = gmdate('Y-m-d H:i:s', $parsed);
        }

        $actor = $this->sessions->authenticate($adminSessionToken, $now);
        if ($actor === null || !$this->authorization->allows(
            $actor->userId,
            'profile.badge.assign',
            [],
            $actor->authLevel
        )) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $profile = $this->pdo->prepare(
                "SELECT lifecycle_state, owner_user_id FROM companion_profiles WHERE id=:profile FOR UPDATE"
            );
            $profile->execute(['profile' => $profileId]);
            $profileRow = $profile->fetch(PDO::FETCH_ASSOC);
            if (!is_array($profileRow) || !in_array($profileRow['lifecycle_state'], ['APPROVED', 'PUBLISHED'], true)
                || hash_equals((string) $profileRow['owner_user_id'], $actor->userId)) {
                $this->pdo->rollBack();
                return false;
            }

            $badge = $this->pdo->prepare(
                'SELECT id FROM profile_badges WHERE badge_key=:key AND is_active=1'
            );
            $badge->execute(['key' => $badgeKey]);
            $badgeId = $badge->fetchColumn();
            if (!is_string($badgeId) && !is_int($badgeId)) {
                $this->pdo->rollBack();
                return false;
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $revokePrevious = $this->pdo->prepare(
                'UPDATE companion_profile_badges SET revoked_at=:revoked
                 WHERE profile_id=:profile AND badge_id=:badge AND revoked_at IS NULL'
            );
            $revokePrevious->execute([
                'revoked' => $timestamp,
                'profile' => $profileId,
                'badge' => $badgeId,
            ]);
            if ($revokePrevious->rowCount() > 0) {
                $this->recordEvent($profileId, (int) $badgeId, $actor->userId, 'REPLACED', 'REPLACED_BY_NEW_ASSIGNMENT', $timestamp);
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO companion_profile_badges
                    (profile_id, badge_id, assigned_by, assigned_at, expires_at, reason_code)
                 VALUES (:profile, :badge, :actor, :assigned, :expires, :reason)'
            );
            $insert->execute([
                'profile' => $profileId,
                'badge' => $badgeId,
                'actor' => $actor->userId,
                'assigned' => $timestamp,
                'expires' => $expiry,
                'reason' => $reasonCode,
            ]);
            $this->recordEvent($profileId, (int) $badgeId, $actor->userId, 'ASSIGNED', $reasonCode, $timestamp);
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function revoke(string $adminSessionToken, string $profileId, string $badgeKey, ?int $now = null): bool
    {
        if (!in_array($badgeKey, ['EDITOR_PICK', 'VIP'], true)) {
            return false;
        }
        $now ??= time();
        $actor = $this->sessions->authenticate($adminSessionToken, $now);
        if ($actor === null || !$this->authorization->allows(
            $actor->userId,
            'profile.badge.assign',
            [],
            $actor->authLevel
        )) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $profile = $this->pdo->prepare('SELECT id, owner_user_id FROM companion_profiles WHERE id=:profile FOR UPDATE');
            $profile->execute(['profile' => $profileId]);
            $profileRow = $profile->fetch(PDO::FETCH_ASSOC);
            if (!is_array($profileRow) || hash_equals((string) $profileRow['owner_user_id'], $actor->userId)) {
                $this->pdo->rollBack();
                return false;
            }
            $badge = $this->pdo->prepare('SELECT id FROM profile_badges WHERE badge_key=:key AND is_active=1');
            $badge->execute(['key' => $badgeKey]);
            $badgeId = $badge->fetchColumn();
            if (!is_string($badgeId) && !is_int($badgeId)) {
                $this->pdo->rollBack();
                return false;
            }
            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                'UPDATE companion_profile_badges SET revoked_at=:revoked
                 WHERE profile_id=:profile AND badge_id=:badge AND revoked_at IS NULL'
            );
            $update->execute(['revoked' => $timestamp, 'profile' => $profileId, 'badge' => $badgeId]);
            if ($update->rowCount() < 1) {
                $this->pdo->rollBack();
                return false;
            }
            $this->recordEvent($profileId, (int) $badgeId, $actor->userId, 'REVOKED', 'STAFF_REVOKED', $timestamp);
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function recordEvent(
        string $profileId,
        int $badgeId,
        string $actorId,
        string $eventType,
        string $reasonCode,
        string $timestamp,
    ): void {
        $event = $this->pdo->prepare(
            'INSERT INTO profile_badge_events
                (profile_id, badge_id, actor_user_id, event_type, reason_code, created_at)
             VALUES (:profile, :badge, :actor, :event, :reason, :created)'
        );
        $event->execute([
            'profile' => $profileId,
            'badge' => $badgeId,
            'actor' => $actorId,
            'event' => $eventType,
            'reason' => $reasonCode,
            'created' => $timestamp,
        ]);
    }
}
