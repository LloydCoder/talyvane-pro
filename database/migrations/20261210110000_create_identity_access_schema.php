<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $tables = [
            "CREATE TABLE users (
                id CHAR(36) NOT NULL PRIMARY KEY,
                email VARCHAR(254) NOT NULL,
                email_normalized VARCHAR(254) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                status VARCHAR(24) NOT NULL,
                email_verified_at DATETIME NULL,
                password_changed_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                UNIQUE KEY uq_users_email_normalized (email_normalized),
                KEY idx_users_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE identity_tokens (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                purpose VARCHAR(32) NOT NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                consumed_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uq_identity_tokens_hash (token_hash),
                KEY idx_identity_tokens_user_purpose (user_id, purpose, consumed_at),
                KEY idx_identity_tokens_expiry (expires_at),
                CONSTRAINT fk_identity_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE roles (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                role_slug VARCHAR(64) NOT NULL,
                role_name VARCHAR(100) NOT NULL,
                mfa_required TINYINT(1) NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                UNIQUE KEY uq_roles_slug (role_slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE permissions (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                permission_key VARCHAR(120) NOT NULL,
                description VARCHAR(255) NOT NULL,
                requires_mfa TINYINT(1) NOT NULL DEFAULT 0,
                UNIQUE KEY uq_permissions_key (permission_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE role_permissions (
                role_id INT UNSIGNED NOT NULL,
                permission_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (role_id, permission_id),
                CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
                CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE user_roles (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                role_id INT UNSIGNED NOT NULL,
                scope_type VARCHAR(16) NOT NULL,
                scope_id VARCHAR(64) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_role_scope (user_id, role_id, scope_type, scope_id),
                KEY idx_user_roles_scope (scope_type, scope_id),
                CONSTRAINT fk_user_roles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_user_roles_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE auth_sessions (
                id CHAR(36) NOT NULL PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                token_hash CHAR(64) NOT NULL,
                csrf_hash CHAR(64) NOT NULL,
                auth_level TINYINT UNSIGNED NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                last_activity_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                revoked_at DATETIME NULL,
                ip_fingerprint CHAR(64) NULL,
                user_agent_fingerprint CHAR(64) NULL,
                UNIQUE KEY uq_auth_sessions_token_hash (token_hash),
                KEY idx_auth_sessions_user_active (user_id, revoked_at),
                KEY idx_auth_sessions_expiry (expires_at),
                CONSTRAINT fk_auth_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE auth_rate_limits (
                bucket_hash CHAR(64) NOT NULL PRIMARY KEY,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                window_started_at DATETIME NOT NULL,
                blocked_until DATETIME NULL,
                KEY idx_auth_rate_limits_blocked (blocked_until)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE auth_mfa_rate_limits (
                user_id CHAR(36) NOT NULL PRIMARY KEY,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                window_started_at DATETIME NOT NULL,
                blocked_until DATETIME NULL,
                KEY idx_auth_mfa_rate_limits_blocked (blocked_until),
                CONSTRAINT fk_auth_mfa_rate_limits_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE auth_challenges (
                id CHAR(36) NOT NULL PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                challenge_hash CHAR(64) NOT NULL,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                expires_at DATETIME NOT NULL,
                consumed_at DATETIME NULL,
                verified_at DATETIME NULL,
                assurance_consumed_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uq_auth_challenges_hash (challenge_hash),
                KEY idx_auth_challenges_user (user_id, expires_at),
                KEY idx_auth_challenges_assurance (user_id, assurance_consumed_at, verified_at),
                CONSTRAINT fk_auth_challenges_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE mfa_methods (
                id CHAR(36) NOT NULL PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                method_type VARCHAR(16) NOT NULL,
                secret_ciphertext TEXT NOT NULL,
                status VARCHAR(16) NOT NULL,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                last_used_step BIGINT NULL,
                expires_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                confirmed_at DATETIME NULL,
                KEY idx_mfa_methods_user_status (user_id, status),
                CONSTRAINT fk_mfa_methods_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE mfa_recovery_codes (
                id CHAR(36) NOT NULL PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                code_hash CHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                UNIQUE KEY uq_mfa_recovery_hash (code_hash),
                KEY idx_mfa_recovery_user (user_id, used_at),
                CONSTRAINT fk_mfa_recovery_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE verification_cases (
                id CHAR(36) NOT NULL PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                verification_type VARCHAR(16) NOT NULL,
                status VARCHAR(24) NOT NULL,
                provider VARCHAR(80) NOT NULL,
                provider_reference_hash CHAR(64) NULL,
                assurance_level VARCHAR(32) NULL,
                expires_at DATETIME NULL,
                reviewed_by CHAR(36) NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_verification_user_type (user_id, verification_type, created_at),
                KEY idx_verification_status (status),
                CONSTRAINT fk_verification_case_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_verification_case_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE verification_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                case_id CHAR(36) NOT NULL,
                actor_type VARCHAR(16) NOT NULL,
                actor_user_id CHAR(36) NULL,
                event_type VARCHAR(32) NOT NULL,
                previous_status VARCHAR(24) NULL,
                new_status VARCHAR(24) NOT NULL,
                reason_code VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_verification_events_case (case_id, created_at),
                CONSTRAINT fk_verification_events_case FOREIGN KEY (case_id) REFERENCES verification_cases(id) ON DELETE CASCADE,
                CONSTRAINT fk_verification_events_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE verification_webhook_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                provider VARCHAR(80) NOT NULL,
                provider_event_id VARCHAR(190) NOT NULL,
                payload_hash CHAR(64) NOT NULL,
                processed_at DATETIME NOT NULL,
                UNIQUE KEY uq_verification_provider_event (provider, provider_event_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE security_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id CHAR(36) NULL,
                event_code VARCHAR(64) NOT NULL,
                ip_fingerprint CHAR(64) NULL,
                user_agent_fingerprint CHAR(64) NULL,
                context_json TEXT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_security_events_user (user_id, created_at),
                KEY idx_security_events_code (event_code, created_at),
                CONSTRAINT fk_security_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        foreach ($tables as $sql) {
            $pdo->exec($sql);
        }

        $roles = [
            ['client', 'Client', 0],
            ['companion', 'Companion', 0],
            ['agency_manager', 'Agency Manager', 1],
            ['agency_staff', 'Agency Staff', 1],
            ['concierge_operator', 'Concierge Operator', 1],
            ['verification_reviewer', 'Verification Reviewer', 1],
            ['safety_reviewer', 'Safety Reviewer', 1],
            ['finance_operator', 'Finance Operator', 1],
            ['content_editor', 'Content Editor', 0],
            ['support_operator', 'Support Operator', 1],
            ['security_administrator', 'Security Administrator', 1],
            ['super_admin', 'Super Administrator', 1],
            ['service_account', 'Service Account', 1],
        ];
        $insertRole = $pdo->prepare('INSERT INTO roles (role_slug, role_name, mfa_required) VALUES (:slug, :name, :mfa)');
        foreach ($roles as [$slug, $name, $mfa]) {
            $insertRole->execute(['slug' => $slug, 'name' => $name, 'mfa' => $mfa]);
        }

        $permissions = [
            ['account.read', 'Read own account', 0],
            ['account.update', 'Update own account', 0],
            ['account.status.manage', 'Suspend or restore accounts under policy', 1],
            ['session.revoke', 'Revoke own sessions', 0],
            ['privacy.request', 'Submit own privacy requests', 0],
            ['profile.manage', 'Manage own companion profile', 0],
            ['agency.operations.read', 'Read assigned agency operations', 1],
            ['agency.operations.manage', 'Manage assigned agency operations', 1],
            ['concierge.enquiry.manage', 'Manage assigned concierge enquiries', 1],
            ['verification.case.read', 'Read assigned verification case metadata', 1],
            ['verification.review', 'Review assigned verification cases', 1],
            ['safety.case.read', 'Read assigned safety cases', 1],
            ['safety.case.manage', 'Manage assigned safety cases', 1],
            ['finance.operations.read', 'Read approved finance operations', 1],
            ['content.manage', 'Manage public content', 0],
            ['support.account.read', 'Read limited assigned support context', 1],
            ['security.audit.read', 'Read security audit events', 1],
            ['security.sessions.revoke', 'Revoke compromised sessions', 1],
            ['platform.settings.manage', 'Manage approved platform settings', 1],
            ['user.roles.manage', 'Manage user role assignments', 1],
            ['verification.case.assign', 'Assign verification cases', 1],
        ];
        $insertPermission = $pdo->prepare(
            'INSERT INTO permissions (permission_key, description, requires_mfa) VALUES (:key, :description, :mfa)'
        );
        foreach ($permissions as [$key, $description, $mfa]) {
            $insertPermission->execute(['key' => $key, 'description' => $description, 'mfa' => $mfa]);
        }

        $rolePermissions = [
            'client' => ['account.read', 'account.update', 'session.revoke', 'privacy.request'],
            'companion' => ['account.read', 'account.update', 'session.revoke', 'privacy.request', 'profile.manage'],
            'agency_manager' => ['agency.operations.read', 'agency.operations.manage'],
            'agency_staff' => ['agency.operations.read'],
            'concierge_operator' => ['concierge.enquiry.manage'],
            'verification_reviewer' => ['verification.case.read', 'verification.review'],
            'safety_reviewer' => ['safety.case.read', 'safety.case.manage'],
            'finance_operator' => ['finance.operations.read'],
            'content_editor' => ['content.manage'],
            'support_operator' => ['support.account.read'],
            'security_administrator' => ['security.audit.read', 'security.sessions.revoke', 'account.status.manage'],
            'super_admin' => ['platform.settings.manage', 'user.roles.manage', 'verification.case.assign', 'account.status.manage'],
        ];
        $link = $pdo->prepare(
            'INSERT INTO role_permissions (role_id, permission_id)
             SELECT r.id, p.id FROM roles r CROSS JOIN permissions p
             WHERE r.role_slug = :role_slug AND p.permission_key = :permission_key'
        );
        foreach ($rolePermissions as $role => $keys) {
            foreach ($keys as $key) {
                $link->execute(['role_slug' => $role, 'permission_key' => $key]);
            }
        }
    }

    public function down(PDO $pdo): void
    {
        foreach ([
            'security_events',
            'verification_webhook_events',
            'verification_events',
            'verification_cases',
            'mfa_recovery_codes',
            'mfa_methods',
            'auth_challenges',
            'auth_mfa_rate_limits',
            'auth_rate_limits',
            'auth_sessions',
            'user_roles',
            'role_permissions',
            'permissions',
            'roles',
            'identity_tokens',
            'users',
        ] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
