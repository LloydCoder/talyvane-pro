<?php

declare(strict_types=1);

use Talyvane\\Core\\Database\\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $permissions = [
            ['jurisdiction.policy.manage', 'Create and submit jurisdiction service policies', 1],
            ['jurisdiction.policy.approve', 'Independently approve jurisdiction service policies', 1],
            ['jurisdiction.policy.suspend', 'Suspend jurisdiction service policies', 1],
        ];
        $insert = $pdo->prepare(
            'INSERT INTO permissions (permission_key, description, requires_mfa)
             SELECT :permission_key, :description, :requires_mfa
             WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE permission_key = :existing_key)'
        );
        foreach ($permissions as [$key, $description, $mfa]) {
            $insert->execute([
                'permission_key' => $key,
                'description' => $description,
                'requires_mfa' => $mfa,
                'existing_key' => $key,
            ]);
        }

        $link = $pdo->prepare(
            'INSERT INTO role_permissions (role_id, permission_id)
             SELECT r.id, p.id FROM roles r CROSS JOIN permissions p
             WHERE r.role_slug = :role_slug AND p.permission_key = :permission_key
               AND NOT EXISTS (
                   SELECT 1 FROM role_permissions rp
                   WHERE rp.role_id = r.id AND rp.permission_id = p.id
               )'
        );
        foreach (array_column($permissions, 0) as $key) {
            $link->execute(['role_slug' => 'super_admin', 'permission_key' => $key]);
        }
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec(
            "DELETE rp FROM role_permissions rp
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE p.permission_key IN (
                'jurisdiction.policy.manage',
                'jurisdiction.policy.approve',
                'jurisdiction.policy.suspend'
             )"
        );
        $pdo->exec(
            "DELETE FROM permissions WHERE permission_key IN (
                'jurisdiction.policy.manage',
                'jurisdiction.policy.approve',
                'jurisdiction.policy.suspend'
            )"
        );
    }

    public function isTransactional(): bool
    {
        return true;
    }
};
