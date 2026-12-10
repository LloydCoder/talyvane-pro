<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $permission = $pdo->prepare(
            'INSERT INTO permissions (permission_key, description, requires_mfa)
             VALUES (:key, :description, 1)'
        );
        $permission->execute([
            'key' => 'booking.manage',
            'description' => 'Triage and manage private booking requests',
        ]);

        $grant = $pdo->prepare(
            "INSERT INTO role_permissions (role_id, permission_id)
             SELECT r.id, p.id
             FROM roles r CROSS JOIN permissions p
             WHERE r.role_slug = 'concierge_operator'
               AND p.permission_key = 'booking.manage'"
        );
        $grant->execute();
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec(
            "DELETE rp FROM role_permissions rp
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE p.permission_key = 'booking.manage'"
        );
        $pdo->exec("DELETE FROM permissions WHERE permission_key = 'booking.manage'");
    }

    public function isTransactional(): bool
    {
        return true;
    }
};
