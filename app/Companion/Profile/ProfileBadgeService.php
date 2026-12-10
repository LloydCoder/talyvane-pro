<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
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
            || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1
            || ($expiresAt !== null && strtotime($expiresAt . ' UTC') === false)) {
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
            $revokePrevious = $this->pdo->prepare(
                'UPDATE companion_profile_badges pb INNER JOIN profile_badges b ON b.id=pb.badge_id
                 SET pb.revoked_at=:revoked WHERE pb.profile_id=:profile AND b.badge_key=:badge AND pb.revoked_at IS NULL'
            );
            $revokePrevious->execute([
                'revoked' => gmdate('Y-m-d H:i:s', $now),
                'profile' => $profileId,
                'badge' => $badgeKey,
            ]);
            $insert = $this->pdo->prepare(
            'INSERT INTO companion_profile_badges (profile_id, badge_id, assigned_by, assigned_at, expires_at, reason_code)
             SELECT :profile, b.id, :actor, :assigned, :expires, :reason
             FROM profile_badges b
             INNER JOIN companion_profiles p ON p.id=:profile_check
             WHERE b.badge_key=:badge AND b.is_active=1 AND p.lifecycle_state IN (\'APPROVED\', \'PUBLISHED\')'
        );
        $insert->execute([
            'profile' => $profileId,
            'actor' => $actor->userId,
            'assigned' => gmdate('Y-m-d H:i:s', $now),
            'expires' => $expiresAt,
            'reason' => $reasonCode,
            'profile_check' => $profileId,
            'badge' => $badgeKey,
        ]);

            $inserted = $insert->rowCount() === 1;
            $this->pdo->commit();
            return $inserted;
        } catch (\\Throwable $exception) {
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

        $update = $this->pdo->prepare(
            'UPDATE companion_profile_badges pb
             INNER JOIN profile_badges b ON b.id=pb.badge_id
             SET pb.revoked_at=:revoked
             WHERE pb.profile_id=:profile AND b.badge_key=:badge AND pb.revoked_at IS NULL'
        );
        $update->execute([
            'revoked' => gmdate('Y-m-d H:i:s', $now),
            'profile' => $profileId,
            'badge' => $badgeKey,
        ]);

        return $update->rowCount() > 0;
    }
}
