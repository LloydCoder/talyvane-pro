<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use RuntimeException;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class ProfileCategoryService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function request(string $sessionToken, string $profileId, int $categoryId, ?int $now = null): bool
    {
        $now ??= time();
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || !$this->authorization->allows(
            $actor->userId,
            'profile.manage',
            ['owner_id' => $actor->userId],
            $actor->authLevel
        )) {
            return false;
        }

        $profile = $this->pdo->prepare(
            'SELECT country_code FROM companion_profiles WHERE id=:profile AND owner_user_id=:owner'
        );
        $profile->execute(['profile' => $profileId, 'owner' => $actor->userId]);
        $country = $profile->fetchColumn();
        if (!is_string($country)) {
            return false;
        }
        $category = $this->pdo->prepare(
            'SELECT id FROM companion_categories
             WHERE id=:id AND is_active=1 AND (jurisdiction_code IS NULL OR jurisdiction_code=:country)'
        );
        $category->execute(['id' => $categoryId, 'country' => $country]);
        $categoryIdValue = $category->fetchColumn();
        if (!is_string($categoryIdValue) && !is_int($categoryIdValue)) {
            return false;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO companion_profile_categories (profile_id, category_id, consented_at, approved_by, approved_at)
             VALUES (:profile, :category, :consented, NULL, NULL)
             ON DUPLICATE KEY UPDATE consented_at=VALUES(consented_at), approved_by=NULL, approved_at=NULL'
        );
        $statement->execute([
            'profile' => $profileId,
            'category' => $categoryId,
            'consented' => gmdate('Y-m-d H:i:s', $now),
        ]);

        return true;
    }

    public function approve(
        string $reviewerSessionToken,
        string $profileId,
        int $categoryId,
        string $caseId,
        ?int $now = null,
    ): bool {
        $now ??= time();
        $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
        if ($reviewer === null || !$this->authorization->allows(
            $reviewer->userId,
            'profile.moderate',
            ['case_id' => $caseId],
            $reviewer->authLevel
        )) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $case = $this->pdo->prepare(
                "SELECT c.id, c.assigned_reviewer_id, p.owner_user_id
                 FROM profile_moderation_cases c
                 INNER JOIN companion_profiles p ON p.id=c.profile_id
                 WHERE c.id=:case AND c.profile_id=:profile AND c.status IN ('OPEN', 'IN_REVIEW') FOR UPDATE"
            );
            $case->execute(['case' => $caseId, 'profile' => $profileId]);
            $caseRow = $case->fetch(PDO::FETCH_ASSOC);
            if (!is_array($caseRow)
                || hash_equals((string) $caseRow['owner_user_id'], $reviewer->userId)
                || (is_string($caseRow['assigned_reviewer_id'])
                    && !hash_equals($caseRow['assigned_reviewer_id'], $reviewer->userId))) {
                $this->pdo->rollBack();
                return false;
            }

            $category = $this->pdo->prepare(
                "SELECT c.id FROM companion_categories c
                 INNER JOIN companion_profiles p ON p.id=:profile
                 WHERE c.id=:category AND c.is_active=1
                   AND (c.jurisdiction_code IS NULL OR c.jurisdiction_code=p.country_code)"
            );
            $category->execute(['profile' => $profileId, 'category' => $categoryId]);
            $categoryValue = $category->fetchColumn();
            if (!is_string($categoryValue) && !is_int($categoryValue)) {
                $this->pdo->rollBack();
                return false;
            }

            $update = $this->pdo->prepare(
                'UPDATE companion_profile_categories SET approved_by=:reviewer, approved_at=:approved
                 WHERE profile_id=:profile AND category_id=:category AND approved_at IS NULL'
            );
            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update->execute([
                'reviewer' => $reviewer->userId,
                'approved' => $timestamp,
                'profile' => $profileId,
                'category' => $categoryId,
            ]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return false;
            }
            $event = $this->pdo->prepare(
                "INSERT INTO profile_moderation_events (case_id, actor_user_id, event_type, reason_code, created_at)
                 VALUES (:case, :actor, 'CATEGORY_APPROVED', 'CATEGORY_REVIEWED', :created)"
            );
            $event->execute([
                'case' => $caseId,
                'actor' => $reviewer->userId,
                'created' => $timestamp,
            ]);
            $this->pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
