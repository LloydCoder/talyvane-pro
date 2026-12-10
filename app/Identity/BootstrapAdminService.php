<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Security\PasswordHasher;
use Talyvane\Identity\Security\PasswordPolicy;

final class BootstrapAdminService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly PasswordHasher $passwordHasher,
    ) {
    }

    public function bootstrap(string $email, string $password): string
    {
        $email = trim($email);
        if (
            strlen($email) > 254
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $password === ''
        ) {
            throw new RuntimeException('A valid email and a password of at least 16 characters are required.');
        }

        PasswordPolicy::assertValid($password, 16);

        $this->pdo->beginTransaction();
        try {
            $roleLock = $this->pdo->query("SELECT id FROM roles WHERE role_slug = 'super_admin' AND is_active = 1 FOR UPDATE");
            $superAdminRoleId = $roleLock->fetchColumn();
            if (!is_numeric($superAdminRoleId)) {
                throw new RuntimeException('Super administrator role is unavailable.');
            }

            $existing = $this->pdo->prepare('SELECT COUNT(*) FROM user_roles WHERE role_id = :role_id');
            $existing->execute(['role_id' => $superAdminRoleId]);
            if ((int) $existing->fetchColumn() > 0) {
                throw new RuntimeException('Initial administrator bootstrap is already complete.');
            }

            $userId = self::uuid();
            $insert = $this->pdo->prepare(
                "INSERT INTO users
                    (id, email, email_normalized, password_hash, status, email_verified_at, created_at, updated_at)
                 VALUES (:id, :email, :normalized, :password_hash, 'ACTIVE', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $insert->execute([
                'id' => $userId,
                'email' => $email,
                'normalized' => strtolower($email),
                'password_hash' => $this->passwordHasher->hash($password),
            ]);

            $role = $this->pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 SELECT :user_id, id, 'global', NULL FROM roles
                 WHERE role_slug = 'super_admin' AND is_active = 1"
            );
            $role->execute(['user_id' => $userId]);
            if ($role->rowCount() !== 1) {
                throw new RuntimeException('Super administrator role is unavailable.');
            }

            $audit = $this->pdo->prepare(
                "INSERT INTO security_events (user_id, event_code, context_json, created_at)
                 VALUES (:user_id, 'INITIAL_ADMIN_BOOTSTRAPPED', :context_json, UTC_TIMESTAMP())"
            );
            $audit->execute([
                'user_id' => $userId,
                'context_json' => json_encode(['method' => 'CLI_ONE_TIME'], JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
            return $userId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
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
