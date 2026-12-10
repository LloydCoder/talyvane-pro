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

        $user = $this->pdo->prepare('SELECT status FROM users WHERE id = :id LIMIT 1');
        $user->execute(['id' => $userId]);
        if ($user->fetchColumn() !== 'ACTIVE') {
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

    public function assignRole(string $userId, string $roleSlug, string $scopeType, ?string $scopeId = null): void
    {
        if (!in_array($scopeType, ['global', 'own', 'agency', 'case'], true)) {
            throw new \InvalidArgumentException('Unsupported role scope.');
        }
        if (($scopeType === 'global' || $scopeType === 'own') && $scopeId !== null) {
            throw new \InvalidArgumentException('Global and own scopes must not carry a scope identifier.');
        }
        if (in_array($scopeType, ['agency', 'case'], true) && ($scopeId === null || $scopeId === '')) {
            throw new \InvalidArgumentException('Scoped role assignment requires a scope identifier.');
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
             SELECT :user_id, r.id, :scope_type, :scope_id FROM roles r
             WHERE r.role_slug = :role_slug AND r.is_active = 1'
        );
        $statement->execute([
            'user_id' => $userId,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'role_slug' => $roleSlug,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Role assignment could not be created.');
        }
    }
}
