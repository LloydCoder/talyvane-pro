<?php

declare(strict_types=1);

use Talyvane\Companion\Profile\CompanionProfileService;
use Talyvane\Core\Database\Migration;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'companion profiles enforce owner isolation and immutable submission revisions' => static function (): void {
        $pdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) getenv('DB_HOST'),
                (int) (getenv('DB_PORT') ?: 3306),
                (string) getenv('DB_NAME')
            ),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );

        $identityMigration = require dirname(__DIR__, 2) . '/database/migrations/20261210110000_create_identity_access_schema.php';
        $profileMigration = require dirname(__DIR__, 2) . '/database/migrations/20261210130000_create_companion_profile_domain.php';
        if (!$identityMigration instanceof Migration || !$profileMigration instanceof Migration) {
            throw new RuntimeException('Expected both identity and profile migrations to implement Migration.');
        }

        $identityMigration->up($pdo);
        $profileMigration->up($pdo);

        $userIds = [];
        try {
            $insertUser = $pdo->prepare(
                "INSERT INTO users
                    (id, email, email_normalized, password_hash, status, email_verified_at, created_at, updated_at)
                 VALUES (:id, :email, :normalized, :password, 'ACTIVE', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $role = $pdo->prepare("SELECT id FROM roles WHERE role_slug='companion'");
            $role->execute();
            $roleId = $role->fetchColumn();
            if (!is_string($roleId) && !is_int($roleId)) {
                throw new RuntimeException('Companion role was not seeded by the identity migration.');
            }

            for ($index = 1; $index <= 2; ++$index) {
                $id = sprintf('00000000-0000-4000-8000-%012d', $index);
                $email = 'profile-owner-' . $index . '@example.test';
                $insertUser->execute([
                    'id' => $id,
                    'email' => $email,
                    'normalized' => $email,
                    'password' => password_hash('test-only-password', PASSWORD_DEFAULT),
                ]);
                $grant = $pdo->prepare(
                    "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                     VALUES (:user, :role, 'global', NULL)"
                );
                $grant->execute(['user' => $id, 'role' => $roleId]);
                $userIds[] = $id;
            }

            $sessions = new SessionService($pdo);
            $authorization = new AuthorizationService($pdo);
            $ownerSession = $sessions->create($userIds[0]);
            $otherSession = $sessions->create($userIds[1]);
            $profiles = new CompanionProfileService($pdo, $sessions, $authorization);
            $profileId = $profiles->createDraft($ownerSession->sessionToken, [
                'display_name' => 'Test Companion',
                'headline' => 'A private profile draft',
                'biography' => 'A safe test biography with no personal contact details.',
                'region_label' => 'Central District',
                'country_code' => 'NG',
            ]);

            if ($profiles->ownedProfile($otherSession->sessionToken, $profileId) !== null) {
                throw new RuntimeException('A different companion account must not read another profile.');
            }
            if ($profiles->saveDraft($otherSession->sessionToken, $profileId, [
                'display_name' => 'Attacker',
                'headline' => 'Attempted takeover',
                'biography' => 'This must never be written.',
                'region_label' => 'Unknown',
                'country_code' => 'NG',
            ])) {
                throw new RuntimeException('A different companion account must not edit another profile.');
            }
            if ($profiles->submit($otherSession->sessionToken, $profileId) !== null) {
                throw new RuntimeException('A different companion account must not submit another profile.');
            }

            if (!$profiles->saveDraft($ownerSession->sessionToken, $profileId, [
                'display_name' => 'Test Companion Updated',
                'headline' => 'Updated profile headline',
                'biography' => 'Updated safe biography.',
                'region_label' => 'Central District',
                'country_code' => 'NG',
            ])) {
                throw new RuntimeException('The owner should be able to update their own draft.');
            }

            $revisionId = $profiles->submit($ownerSession->sessionToken, $profileId);
            if (!is_string($revisionId)) {
                throw new RuntimeException('The owner should be able to submit their own profile.');
            }

            $revision = $pdo->prepare(
                'SELECT snapshot_json, content_hash, revision_number FROM companion_profile_revisions WHERE id=:id'
            );
            $revision->execute(['id' => $revisionId]);
            $revisionRow = $revision->fetch();
            if (!is_array($revisionRow)
                || (int) $revisionRow['revision_number'] !== 1
                || !hash_equals((string) $revisionRow['content_hash'], hash('sha256', (string) $revisionRow['snapshot_json']))) {
                throw new RuntimeException('Submitted revision must be immutable and hash-bound.');
            }

            $state = $pdo->prepare('SELECT lifecycle_state, current_revision_id FROM companion_profiles WHERE id=:id');
            $state->execute(['id' => $profileId]);
            $profileState = $state->fetch();
            if (!is_array($profileState) || $profileState['lifecycle_state'] !== 'SUBMITTED'
                || $profileState['current_revision_id'] !== $revisionId) {
                throw new RuntimeException('Submission must atomically advance profile state and current revision.');
            }

            $case = $pdo->prepare('SELECT COUNT(*) FROM profile_moderation_cases WHERE profile_id=:profile AND revision_id=:revision');
            $case->execute(['profile' => $profileId, 'revision' => $revisionId]);
            if ((int) $case->fetchColumn() !== 1) {
                throw new RuntimeException('Every submitted revision must create a moderation case.');
            }
        } finally {
            $profileMigration->down($pdo);
            $identityMigration->down($pdo);
        }
    },
];
