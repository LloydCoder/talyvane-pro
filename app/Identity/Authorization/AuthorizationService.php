<?php

declare(strict_types=1);

namespace Talyvane\Identity\Authorization;

use PDO;

final class AuthorizationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationPolicy $policy = new AuthorizationPolicy(),
    ) {
    }

    /** @param array<string, string|null> $resource */
    public function allows(string $userId, string $permission, array $resource, int $authLevel = 1): bool
    {
        if ($userId === '' || $permission === '') {
            return false;
        }

        $user = $this->pdo->prepare('SELECT status, email_verified_at FROM users WHERE id = :id LIMIT 1');
        $user->execute(['id' => $userId]);
        $userState = $user->fetch();
        if (!is_array($userState) || $userState['status'] !== 'ACTIVE' || $userState['email_verified_at'] === null) {
            return false;
        }

        $query = $this->pdo->prepare(
            'SELECT p.permission_key AS permission, ur.scope_type, ur.scope_id, p.requires_mfa
             FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             INNER JOIN role_permissions rp ON rp.role_id = r.id
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = :user_id AND r.is_active = 1'
        );
        $query->execute(['user_id' => $userId]);
        $grants = [];
        foreach ($query->fetchAll() as $row) {
            if ((int) $row['requires_mfa'] === 1 && $authLevel < 2) {
                continue;
            }
            $grants[] = [
                'permission' => (string) $row['permission'],
                'scope_type' => (string) $row['scope_type'],
                'scope_id' => $row['scope_id'] === null ? null : (string) $row['scope_id'],
            ];
        }

        return $this->policy->allows($grants, $permission, $userId, $resource);
    }
}
