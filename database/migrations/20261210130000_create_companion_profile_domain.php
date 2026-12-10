<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $tables = [
            "CREATE TABLE companion_profiles (
                id CHAR(36) NOT NULL PRIMARY KEY,
                owner_user_id CHAR(36) NOT NULL,
                slug VARCHAR(120) NOT NULL,
                lifecycle_state VARCHAR(24) NOT NULL DEFAULT 'DRAFT',
                display_name VARCHAR(100) NOT NULL,
                headline VARCHAR(180) NOT NULL DEFAULT '',
                biography TEXT NOT NULL,
                region_label VARCHAR(100) NOT NULL DEFAULT '',
                country_code CHAR(2) NOT NULL,
                publication_consent_at DATETIME NULL,
                publication_consent_revoked_at DATETIME NULL,
                jurisdiction_status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
                current_revision_id CHAR(36) NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                submitted_at DATETIME NULL,
                published_at DATETIME NULL,
                suspended_at DATETIME NULL,
                archived_at DATETIME NULL,
                UNIQUE KEY uq_companion_profile_owner (owner_user_id),
                UNIQUE KEY uq_companion_profile_slug (slug),
                KEY idx_companion_profile_state (lifecycle_state, updated_at),
                KEY idx_companion_profile_country (country_code, lifecycle_state),
                CONSTRAINT fk_companion_profile_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE companion_profile_revisions (
                id CHAR(36) NOT NULL PRIMARY KEY,
                profile_id CHAR(36) NOT NULL,
                revision_number INT UNSIGNED NOT NULL,
                snapshot_json LONGTEXT NOT NULL,
                content_hash CHAR(64) NOT NULL,
                submitted_by CHAR(36) NOT NULL,
                submitted_at DATETIME NOT NULL,
                moderation_status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
                UNIQUE KEY uq_profile_revision_number (profile_id, revision_number),
                UNIQUE KEY uq_profile_revision_identity (id, profile_id),
                UNIQUE KEY uq_profile_revision_hash (profile_id, content_hash),
                KEY idx_profile_revision_submitted (profile_id, submitted_at),
                CONSTRAINT fk_profile_revision_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_revision_submitter FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE companion_agency_affiliations (
                id CHAR(36) NOT NULL PRIMARY KEY,
                profile_id CHAR(36) NOT NULL,
                agency_user_id CHAR(36) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
                scope_json JSON NOT NULL,
                starts_at DATETIME NULL,
                ends_at DATETIME NULL,
                created_by CHAR(36) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_profile_agency_active (profile_id, agency_user_id, status, ends_at),
                KEY idx_agency_affiliation_user (agency_user_id, status),
                CONSTRAINT fk_profile_agency_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_agency_user FOREIGN KEY (agency_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_agency_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE companion_agency_affiliation_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                affiliation_id CHAR(36) NOT NULL,
                actor_user_id CHAR(36) NULL,
                event_type VARCHAR(24) NOT NULL,
                reason_code VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_agency_affiliation_event (affiliation_id, created_at),
                CONSTRAINT fk_agency_affiliation_event FOREIGN KEY (affiliation_id) REFERENCES companion_agency_affiliations(id) ON DELETE RESTRICT,
                CONSTRAINT fk_agency_affiliation_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE companion_categories (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                category_key VARCHAR(64) NOT NULL,
                label VARCHAR(100) NOT NULL,
                jurisdiction_code CHAR(2) NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uq_companion_category_key_jurisdiction (category_key, jurisdiction_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE companion_profile_categories (
                profile_id CHAR(36) NOT NULL,
                category_id INT UNSIGNED NOT NULL,
                consented_at DATETIME NOT NULL,
                approved_by CHAR(36) NULL,
                approved_at DATETIME NULL,
                PRIMARY KEY (profile_id, category_id),
                CONSTRAINT fk_profile_category_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_category_category FOREIGN KEY (category_id) REFERENCES companion_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_category_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE media_assets (
                id CHAR(36) NOT NULL PRIMARY KEY,
                uploader_user_id CHAR(36) NOT NULL,
                storage_key VARCHAR(190) NOT NULL,
                content_sha256 CHAR(64) NOT NULL,
                detected_mime VARCHAR(80) NOT NULL,
                byte_size BIGINT UNSIGNED NOT NULL,
                width INT UNSIGNED NOT NULL,
                height INT UNSIGNED NOT NULL,
                scan_status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
                moderation_status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
                retention_status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
                created_at DATETIME NOT NULL,
                scanned_at DATETIME NULL,
                UNIQUE KEY uq_media_storage_key (storage_key),
                KEY idx_media_uploader_state (uploader_user_id, scan_status, moderation_status),
                KEY idx_media_content_hash (content_sha256),
                CONSTRAINT fk_media_asset_uploader FOREIGN KEY (uploader_user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE media_review_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                asset_id CHAR(36) NOT NULL,
                actor_user_id CHAR(36) NULL,
                event_type VARCHAR(32) NOT NULL,
                reason_code VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_media_review_event_asset (asset_id, created_at),
                CONSTRAINT fk_media_review_event_asset FOREIGN KEY (asset_id) REFERENCES media_assets(id) ON DELETE RESTRICT,
                CONSTRAINT fk_media_review_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE media_renditions (
                id CHAR(36) NOT NULL PRIMARY KEY,
                asset_id CHAR(36) NOT NULL,
                rendition_key VARCHAR(190) NOT NULL,
                rendition_type VARCHAR(24) NOT NULL,
                detected_mime VARCHAR(80) NOT NULL,
                content_sha256 CHAR(64) NOT NULL,
                byte_size BIGINT UNSIGNED NOT NULL,
                width INT UNSIGNED NOT NULL,
                height INT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL,
                revoked_at DATETIME NULL,
                UNIQUE KEY uq_media_rendition_key (rendition_key),
                KEY idx_media_rendition_asset (asset_id, revoked_at),
                CONSTRAINT fk_media_rendition_asset FOREIGN KEY (asset_id) REFERENCES media_assets(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE media_rights_grants (
                id CHAR(36) NOT NULL PRIMARY KEY,
                asset_id CHAR(36) NOT NULL,
                subject_user_id CHAR(36) NOT NULL,
                granted_by CHAR(36) NOT NULL,
                purpose VARCHAR(64) NOT NULL,
                channels_json JSON NOT NULL,
                evidence_reference VARCHAR(190) NULL,
                granted_at DATETIME NOT NULL,
                expires_at DATETIME NULL,
                revoked_at DATETIME NULL,
                revoked_by CHAR(36) NULL,
                revocation_reason VARCHAR(64) NULL,
                UNIQUE KEY uq_media_rights_identity (id, asset_id),
                KEY idx_media_rights_active (asset_id, subject_user_id, revoked_at, expires_at),
                CONSTRAINT fk_media_rights_asset FOREIGN KEY (asset_id) REFERENCES media_assets(id) ON DELETE RESTRICT,
                CONSTRAINT fk_media_rights_subject FOREIGN KEY (subject_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_media_rights_grantor FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_media_rights_revoker FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE media_rights_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                grant_id CHAR(36) NOT NULL,
                asset_id CHAR(36) NOT NULL,
                actor_user_id CHAR(36) NULL,
                event_type VARCHAR(16) NOT NULL,
                reason_code VARCHAR(64) NULL,
                channels_json JSON NULL,
                created_at DATETIME NOT NULL,
                KEY idx_media_rights_event_grant (grant_id, created_at),
                CONSTRAINT fk_media_rights_event_grant FOREIGN KEY (grant_id) REFERENCES media_rights_grants(id) ON DELETE RESTRICT,
                CONSTRAINT fk_media_rights_event_asset FOREIGN KEY (asset_id) REFERENCES media_assets(id) ON DELETE RESTRICT,
                CONSTRAINT fk_media_rights_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE companion_profile_media (
                id CHAR(36) NOT NULL PRIMARY KEY,
                profile_id CHAR(36) NOT NULL,
                revision_id CHAR(36) NOT NULL,
                asset_id CHAR(36) NOT NULL,
                rights_grant_id CHAR(36) NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                alt_text VARCHAR(180) NOT NULL,
                is_cover TINYINT(1) NOT NULL DEFAULT 0,
                approved_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uq_profile_revision_asset (revision_id, asset_id),
                KEY idx_profile_media_order (profile_id, revision_id, sort_order),
                CONSTRAINT fk_profile_media_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_media_revision FOREIGN KEY (revision_id, profile_id) REFERENCES companion_profile_revisions(id, profile_id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_media_asset FOREIGN KEY (asset_id) REFERENCES media_assets(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_media_rights FOREIGN KEY (rights_grant_id, asset_id) REFERENCES media_rights_grants(id, asset_id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE profile_moderation_cases (
                id CHAR(36) NOT NULL PRIMARY KEY,
                profile_id CHAR(36) NOT NULL,
                revision_id CHAR(36) NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'OPEN',
                assigned_reviewer_id CHAR(36) NULL,
                opened_at DATETIME NOT NULL,
                closed_at DATETIME NULL,
                KEY idx_profile_moderation_queue (status, opened_at),
                KEY idx_profile_moderation_reviewer (assigned_reviewer_id, status),
                CONSTRAINT fk_profile_moderation_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_moderation_revision FOREIGN KEY (revision_id, profile_id) REFERENCES companion_profile_revisions(id, profile_id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_moderation_reviewer FOREIGN KEY (assigned_reviewer_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE profile_moderation_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                case_id CHAR(36) NOT NULL,
                actor_user_id CHAR(36) NULL,
                event_type VARCHAR(32) NOT NULL,
                reason_code VARCHAR(64) NOT NULL,
                note_private TEXT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_profile_moderation_event_case (case_id, created_at),
                CONSTRAINT fk_profile_moderation_event_case FOREIGN KEY (case_id) REFERENCES profile_moderation_cases(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_moderation_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE profile_badges (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                badge_key VARCHAR(48) NOT NULL,
                label VARCHAR(80) NOT NULL,
                eligibility_rule VARCHAR(80) NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                UNIQUE KEY uq_profile_badge_key (badge_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE companion_profile_badges (
                profile_id CHAR(36) NOT NULL,
                badge_id INT UNSIGNED NOT NULL,
                assigned_by CHAR(36) NULL,
                assigned_at DATETIME NOT NULL,
                expires_at DATETIME NULL,
                revoked_at DATETIME NULL,
                reason_code VARCHAR(64) NOT NULL,
                PRIMARY KEY (profile_id, badge_id, assigned_at),
                KEY idx_profile_badge_active (profile_id, revoked_at, expires_at),
                CONSTRAINT fk_profile_badge_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_badge_badge FOREIGN KEY (badge_id) REFERENCES profile_badges(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_badge_assigner FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE profile_badge_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                profile_id CHAR(36) NOT NULL,
                badge_id INT UNSIGNED NOT NULL,
                actor_user_id CHAR(36) NULL,
                event_type VARCHAR(16) NOT NULL,
                reason_code VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_profile_badge_event (profile_id, badge_id, created_at),
                CONSTRAINT fk_profile_badge_event_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_badge_event_badge FOREIGN KEY (badge_id) REFERENCES profile_badges(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_badge_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE profile_consent_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                profile_id CHAR(36) NOT NULL,
                actor_user_id CHAR(36) NULL,
                consent_version VARCHAR(40) NOT NULL,
                action VARCHAR(16) NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_profile_consent_history (profile_id, created_at),
                CONSTRAINT fk_profile_consent_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_consent_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE profile_compliance_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                profile_id CHAR(36) NOT NULL,
                actor_user_id CHAR(36) NULL,
                previous_status VARCHAR(24) NOT NULL,
                new_status VARCHAR(24) NOT NULL,
                reason_code VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_profile_compliance_history (profile_id, created_at),
                CONSTRAINT fk_profile_compliance_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_compliance_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE companion_profile_publications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                profile_id CHAR(36) NOT NULL,
                revision_id CHAR(36) NOT NULL,
                revision_hash CHAR(64) NOT NULL,
                actor_user_id CHAR(36) NULL,
                action VARCHAR(16) NOT NULL,
                reason_code VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_profile_publication_history (profile_id, created_at),
                KEY idx_profile_publication_revision (revision_id, action),
                CONSTRAINT fk_profile_publication_profile FOREIGN KEY (profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_publication_revision FOREIGN KEY (revision_id, profile_id) REFERENCES companion_profile_revisions(id, profile_id) ON DELETE RESTRICT,
                CONSTRAINT fk_profile_publication_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        foreach ($tables as $sql) {
            $pdo->exec($sql);
        }

        $pdo->exec("INSERT INTO companion_categories (category_key, label, jurisdiction_code, sort_order) VALUES
            ('DINNER_DATES', 'Dinner Dates & Fine Dining', NULL, 10),
            ('TRAVEL_COMPANIONSHIP', 'Travel Companionship', NULL, 20),
            ('VIP_EVENTS', 'VIP Events & Social Occasions', NULL, 30),
            ('EXTENDED_BOOKINGS', 'Extended Bookings', NULL, 40),
            ('DATE_TO_DATE', 'Date-to-Date Companionship', NULL, 50),
            ('LOCAL_GUIDE', 'Personal & Local Guide Services', NULL, 60),
            ('CELEBRATIONS', 'Birthday & Special Celebrations', NULL, 70),
            ('PRIVATE_EXPERIENCES', 'Private & VIP Experiences', NULL, 80),
            ('CUSTOM_REQUESTS', 'Customized Requests', NULL, 90)");

        $pdo->exec("INSERT INTO profile_badges (badge_key, label, eligibility_rule) VALUES
            ('VERIFIED', 'Verified', 'CURRENT_IDENTITY_AND_AGE'),
            ('EDITOR_PICK', 'Editor''s Pick', 'STAFF_REVIEWED_POLICY'),
            ('VIP', 'VIP', 'STAFF_REVIEWED_POLICY')");

        $pdo->exec("INSERT INTO roles (role_slug, role_name, mfa_required)
            SELECT 'profile_moderator', 'Profile Moderator', 1
            WHERE NOT EXISTS (SELECT 1 FROM roles WHERE role_slug = 'profile_moderator')");

        $permissions = [
            ['profile.moderate', 'Review and decide assigned companion profile cases', 1],
            ['profile.media.review', 'Review assigned companion media and rights metadata', 1],
            ['profile.badge.assign', 'Assign policy-governed editorial profile badges', 1],
            ['profile.publication.manage', 'Publish or unpublish eligible profile revisions', 1],
            ['profile.case.assign', 'Assign companion profile moderation cases', 1],
        ];
        $insertPermission = $pdo->prepare(
            'INSERT INTO permissions (permission_key, description, requires_mfa)
             SELECT :permission_key, :description, :requires_mfa
             WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE permission_key = :existing_key)'
        );
        foreach ($permissions as [$key, $description, $mfa]) {
            $insertPermission->execute([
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
        foreach (['profile.moderate', 'profile.media.review'] as $permission) {
            $link->execute(['role_slug' => 'profile_moderator', 'permission_key' => $permission]);
        }
        foreach (['profile.moderate', 'profile.media.review', 'profile.badge.assign', 'profile.publication.manage', 'profile.case.assign'] as $permission) {
            $link->execute(['role_slug' => 'super_admin', 'permission_key' => $permission]);
        }
    }

    public function down(PDO $pdo): void
    {
        foreach ([
            'companion_profile_publications',
            'profile_compliance_events',
            'profile_consent_events',
            'profile_badge_events',
            'companion_profile_badges',
            'profile_badges',
            'profile_moderation_events',
            'profile_moderation_cases',
            'companion_profile_media',
            'media_rights_events',
            'media_rights_grants',
            'media_renditions',
            'media_review_events',
            'media_assets',
            'companion_profile_categories',
            'companion_categories',
            'companion_agency_affiliation_events',
            'companion_agency_affiliations',
            'companion_profile_revisions',
            'companion_profiles',
        ] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }

        foreach (['profile.moderate', 'profile.media.review', 'profile.badge.assign', 'profile.publication.manage', 'profile.case.assign'] as $permission) {
            $delete = $pdo->prepare('DELETE FROM permissions WHERE permission_key = :permission');
            $delete->execute(['permission' => $permission]);
        }
        $pdo->exec("DELETE FROM user_roles WHERE role_id=(SELECT id FROM roles WHERE role_slug='profile_moderator')");
        $pdo->exec("DELETE FROM roles WHERE role_slug = 'profile_moderator'");
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
