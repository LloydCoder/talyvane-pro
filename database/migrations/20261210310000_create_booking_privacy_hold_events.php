<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE booking_privacy_hold_events (
            id CHAR(36) NOT NULL PRIMARY KEY,
            booking_id CHAR(36) NOT NULL,
            sequence_number INT UNSIGNED NOT NULL,
            actor_user_id CHAR(36) NOT NULL,
            event_type VARCHAR(16) NOT NULL,
            reason_code VARCHAR(64) NOT NULL,
            occurred_at DATETIME NOT NULL,
            UNIQUE KEY uq_booking_privacy_hold_sequence (booking_id, sequence_number),
            KEY idx_booking_privacy_hold_history (booking_id, sequence_number),
            CONSTRAINT fk_booking_privacy_hold_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
            CONSTRAINT fk_booking_privacy_hold_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT chk_booking_privacy_hold_event CHECK (event_type IN ('PLACED', 'RELEASED'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $permission = $pdo->prepare(
            'INSERT INTO permissions (permission_key, description, requires_mfa)
             VALUES (:key, :description, 1)'
        );
        $permission->execute([
            'key' => 'booking.privacy.manage',
            'description' => 'Place and release legal or regulatory privacy holds on private booking records',
        ]);
        $grant = $pdo->prepare(
            "INSERT INTO role_permissions (role_id, permission_id)
             SELECT r.id, p.id
             FROM roles r CROSS JOIN permissions p
             WHERE r.role_slug IN ('security_administrator', 'super_admin')
               AND p.permission_key = 'booking.privacy.manage'"
        );
        $grant->execute();
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec(
            "DELETE rp FROM role_permissions rp
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE p.permission_key = 'booking.privacy.manage'"
        );
        $pdo->exec("DELETE FROM permissions WHERE permission_key = 'booking.privacy.manage'");
        $pdo->exec('DROP TABLE booking_privacy_hold_events');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
