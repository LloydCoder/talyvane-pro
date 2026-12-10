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
        if (!is_string($category->fetchColumn()) && !is_int($category->fetchColumn())) {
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

        $case = $this->pdo->prepare(
            "SELECT id FROM profile_moderation_cases
             WHERE id=:case AND profile_id=:profile AND status IN ('OPEN', 'IN_REVIEW')"
        );
        $case->execute(['case' => $caseId, 'profile' => $profileId]);
        if (!is_string($case->fetchColumn())) {
            return false;
        }

        $update = $this->pdo->prepare(
            'UPDATE companion_profile_categories SET approved_by=:reviewer, approved_at=:approved
             WHERE profile_id=:profile AND category_id=:category AND approved_at IS NULL'
        );
        $update->execute([
            'reviewer' => $reviewer->userId,
            'approved' => gmdate('Y-m-d H:i:s', $now),
            'profile' => $profileId,
            'category' => $categoryId,
        ]);
        return $update->rowCount() === 1;
    }
}
