<?php

declare(strict_types=1);

use Talyvane\Companion\Media\MediaRightsService;
use Talyvane\Companion\Media\MediaReviewService;
use Talyvane\Companion\Media\MediaPreviewService;
use Talyvane\Companion\Media\MediaRenditionService;
use Talyvane\Companion\Profile\CompanionProfileService;
use Talyvane\Companion\Profile\ProfileConsentService;
use Talyvane\Companion\Profile\ProfileMediaService;
use Talyvane\Companion\Profile\ProfileModerationService;
use Talyvane\Companion\Profile\ProfileComplianceService;
use Talyvane\Companion\Profile\ProfileCategoryService;
use Talyvane\Companion\Profile\ProfileBadgeService;
use Talyvane\Companion\Profile\ProfilePublicationService;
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
        $stage = 'migration setup';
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

            // The owner fixture also holds a privileged staff role so this test can
            // prove that ownership overrides staff permissions for self-review.
            $ownerStaffRole = $pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 SELECT :user_id, id, 'global', NULL FROM roles WHERE role_slug='super_admin'"
            );
            $ownerStaffRole->execute(['user_id' => $userIds[0]]);

            $sessions = new SessionService($pdo);
            $authorization = new AuthorizationService($pdo);
            $ownerSession = $sessions->create($userIds[0]);
            $otherSession = $sessions->create($userIds[1]);
            $profiles = new CompanionProfileService($pdo, $sessions, $authorization);
            $stage = 'reject unsafe profile content';
            try {
                $profiles->createDraft($ownerSession->sessionToken, [
                    'display_name' => 'Test Companion',
                    'headline' => 'Private profile',
                    'biography' => 'Contact me at private@example.test',
                    'region_label' => 'Central District',
                    'country_code' => 'NG',
                ]);
                throw new RuntimeException('Direct contact details must be rejected before profile persistence.');
            } catch (RuntimeException $exception) {
                if (!str_contains($exception->getMessage(), 'direct contact details')) {
                    throw $exception;
                }
            }
            $stage = 'create owner draft';
            $profileId = $profiles->createDraft($ownerSession->sessionToken, [
                'display_name' => 'Test Companion',
                'headline' => 'A private profile draft',
                'biography' => 'A safe test biography with no personal contact details.',
                'region_label' => 'Central District',
                'country_code' => 'NG',
            ]);

            $stage = 'enforce cross-account isolation';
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

            $stage = 'save owner draft';
            if (!$profiles->saveDraft($ownerSession->sessionToken, $profileId, [
                'display_name' => 'Test Companion Updated',
                'headline' => 'Updated profile headline',
                'biography' => 'Updated safe biography.',
                'region_label' => 'Central District',
                'country_code' => 'NG',
            ])) {
                throw new RuntimeException('The owner should be able to update their own draft.');
            }

            $stage = 'submit immutable revision';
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

            $moderationRole = $pdo->prepare("SELECT id FROM roles WHERE role_slug='profile_moderator'");
            $moderationRole->execute();
            $moderationRoleId = $moderationRole->fetchColumn();
            $superAdminRole = $pdo->prepare("SELECT id FROM roles WHERE role_slug='super_admin'");
            $superAdminRole->execute();
            $superAdminRoleId = $superAdminRole->fetchColumn();
            if ((!is_string($moderationRoleId) && !is_int($moderationRoleId))
                || (!is_string($superAdminRoleId) && !is_int($superAdminRoleId))) {
                throw new RuntimeException('Profile moderation role fixtures are unavailable.');
            }
            $pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 VALUES (:user_id1, :moderator_role, 'global', NULL), (:user_id2, :super_admin_role, 'global', NULL)"
            )->execute([
                'user_id1' => $userIds[0],
                'user_id2' => $userIds[0],
                'moderator_role' => (int) $moderationRoleId,
                'super_admin_role' => (int) $superAdminRoleId,
            ]);
            $caseIdQuery = $pdo->prepare(
                'SELECT id FROM profile_moderation_cases WHERE profile_id=:profile AND revision_id=:revision LIMIT 1'
            );
            $caseIdQuery->execute(['profile' => $profileId, 'revision' => $revisionId]);
            $caseId = $caseIdQuery->fetchColumn();
            if (!is_string($caseId)) {
                throw new RuntimeException('The profile moderation case was not created.');
            }
            $challengeId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
            $mfaNow = time();
            $mfaDate = gmdate('Y-m-d H:i:s', $mfaNow);
            $pdo->prepare(
                'INSERT INTO auth_challenges
                 (id, user_id, challenge_hash, attempts, expires_at, consumed_at, verified_at, created_at)
                 VALUES (:id, :user, :hash, 0, :expires, :consumed, :verified, :created)'
            )->execute([
                'id' => $challengeId,
                'user' => $userIds[0],
                'hash' => hash('sha256', random_bytes(32)),
                'expires' => gmdate('Y-m-d H:i:s', $mfaNow + 300),
                'consumed' => $mfaDate,
                'verified' => $mfaDate,
                'created' => $mfaDate,
            ]);
            $ownerMfaSession = $sessions->createFromMfaChallenge($userIds[0], $challengeId, $mfaNow);
            if (!$authorization->allows($userIds[0], 'profile.publication.manage', [], 2)
                || !$authorization->allows($userIds[0], 'profile.moderate', ['case_id' => $caseId], 2)
                || !$authorization->allows($userIds[0], 'profile.badge.assign', [], 2)) {
                throw new RuntimeException('The owner fixture must hold the administrative permissions needed to exercise self-service separation.');
            }

            $compliance = new ProfileComplianceService($pdo, $sessions, $authorization);
            if ($compliance->decideJurisdiction(
                $ownerMfaSession->sessionToken,
                $profileId,
                'APPROVED',
                'OWNER_SELF_JURISDICTION',
                $mfaNow
            )) {
                throw new RuntimeException('A profile owner must not approve their own jurisdiction compliance decision.');
            }

            $pdo->prepare(
                "INSERT INTO companion_categories (category_key, label, jurisdiction_code, is_active, sort_order)
                 VALUES ('TEST_PUBLIC_CATEGORY', 'Test public category', 'NG', 1, 0)"
            )->execute();
            $categoryId = (int) $pdo->lastInsertId();
            $categories = new ProfileCategoryService($pdo, $sessions, $authorization);
            if (!$categories->request($ownerSession->sessionToken, $profileId, $categoryId)
                || $categories->approve($ownerMfaSession->sessionToken, $profileId, $categoryId, $caseId, $mfaNow)) {
                throw new RuntimeException('A profile owner may request a category but must not approve that category for their own profile.');
            }

            $pdo->prepare(
                "INSERT INTO profile_badges (badge_key, label, eligibility_rule, is_active)
                 VALUES ('VIP', 'VIP', 'INDEPENDENT_STAFF_DECISION', 1)
                 ON DUPLICATE KEY UPDATE is_active=1"
            )->execute();
            $badgeQuery = $pdo->prepare("SELECT id FROM profile_badges WHERE badge_key='VIP'");
            $badgeQuery->execute();
            $badgeId = (int) $badgeQuery->fetchColumn();
            $pdo->prepare("UPDATE companion_profiles SET lifecycle_state='APPROVED' WHERE id=:id")
                ->execute(['id' => $profileId]);
            $badges = new ProfileBadgeService($pdo, $sessions, $authorization);
            $ownerBadgeAssigned = $badges->assign(
                $ownerMfaSession->sessionToken,
                $profileId,
                'VIP',
                'OWNER_SELF_BADGE',
                null,
                $mfaNow
            );
            $pdo->prepare("UPDATE companion_profiles SET lifecycle_state='SUBMITTED' WHERE id=:id")
                ->execute(['id' => $profileId]);
            $badgeCount = $pdo->prepare(
                'SELECT COUNT(*) FROM companion_profile_badges WHERE profile_id=:profile AND badge_id=:badge AND revoked_at IS NULL'
            );
            $badgeCount->execute(['profile' => $profileId, 'badge' => $badgeId]);
            if ($ownerBadgeAssigned || (int) $badgeCount->fetchColumn() !== 0) {
                throw new RuntimeException('A profile owner must not assign a staff-only VIP badge to their own profile.');
            }

            $profileModeration = new ProfileModerationService($pdo, $sessions, $authorization);
            if ($profileModeration->queue($ownerMfaSession->sessionToken, 25, $mfaNow) !== []
                || $profileModeration->decide($ownerMfaSession->sessionToken, $caseId, 'APPROVE', 'OWNER_SELF_REVIEW', null, $mfaNow)
                || $profileModeration->assignCase($ownerMfaSession->sessionToken, $caseId, $userIds[1], $mfaNow)) {
                throw new RuntimeException('Profile owners must not review or assign reviewers for their own moderation cases.');
            }

            $stage = 'publication consent';
            $consent = new ProfileConsentService($pdo, $sessions, $authorization);
            if ($consent->grant($ownerSession->sessionToken, $profileId, 'unknown-consent-version')) {
                throw new RuntimeException('Unknown publication-consent document versions must be rejected.');
            }
            $stage = 'regrant consent and revoke media rights';
            if (!$consent->grant($ownerSession->sessionToken, $profileId, ProfileConsentService::CURRENT_CONSENT_VERSION)) {
                throw new RuntimeException('The current publication-consent version should be recorded.');
            }
            if (!$consent->revoke($ownerSession->sessionToken, $profileId, ProfileConsentService::CURRENT_CONSENT_VERSION)
                || $consent->revoke($ownerSession->sessionToken, $profileId, ProfileConsentService::CURRENT_CONSENT_VERSION)) {
                throw new RuntimeException('Publication consent must be revocable once and repeated revocation must be rejected.');
            }

            $stage = 'create media asset fixture';
            $assetId = '00000000-0000-4000-9000-000000000001';
            $asset = $pdo->prepare(
                "INSERT INTO media_assets
                    (id, uploader_user_id, storage_key, content_sha256, detected_mime, byte_size,
                     width, height, scan_status, moderation_status, retention_status, created_at)
                 VALUES (:id, :owner, :key, :hash, 'image/jpeg', 100, 500, 500, 'PENDING', 'PENDING', 'ACTIVE', UTC_TIMESTAMP())"
            );
            $asset->execute([
                'id' => $assetId,
                'owner' => $userIds[0],
                'key' => 'test-assets/' . $assetId . '.jpg',
                'hash' => str_repeat('a', 64),
            ]);
            $stage = 'grant media rights';
            $rights = new MediaRightsService($pdo, $sessions, $authorization);
            $grantId = $rights->grant(
                $ownerSession->sessionToken,
                $assetId,
                $userIds[0],
                'PROFILE_PUBLICATION',
                ['PUBLIC_PROFILE']
            );
            $stage = 'attach licensed media';
            $media = new ProfileMediaService($pdo, $sessions, $authorization);
            $associationId = $media->attach(
                $ownerSession->sessionToken,
                $profileId,
                $assetId,
                $grantId,
                'A neutral editorial portrait',
                0,
                true
            );
            if ($associationId === '') {
                throw new RuntimeException('The owner should be able to associate their explicitly licensed asset.');
            }
            $mediaReview = new MediaReviewService($pdo, $sessions, $authorization);
            $mediaPreview = new MediaPreviewService($pdo, $sessions, $authorization, sys_get_temp_dir());
            if ($mediaReview->queue($ownerMfaSession->sessionToken, 25, $mfaNow) !== []
                || $mediaReview->recordScanResult($ownerMfaSession->sessionToken, $assetId, 'CLEAN', 'OWNER_SELF_REVIEW', $mfaNow)
                || $mediaPreview->readForReviewer($ownerMfaSession->sessionToken, $assetId, $mfaNow) !== null) {
                throw new RuntimeException('Profile owners must not scan, preview or approve their own moderation media.');
            }

            if (!$authorization->allows($userIds[0], 'profile.media.review', ['case_id' => $caseId], 2)) {
                throw new RuntimeException('The owner fixture must hold reviewer permission so rendition separation is meaningfully exercised.');
            }
            $renditionRoot = sys_get_temp_dir() . '/talyvane-rendition-' . bin2hex(random_bytes(8));
            $sourceDirectory = $renditionRoot . '/test-assets';
            if (!mkdir($sourceDirectory, 0700, true)) {
                throw new RuntimeException('The private rendition test directory could not be created.');
            }
            $sourcePath = $sourceDirectory . '/' . $assetId . '.jpg';
            $sourceImage = imagecreatetruecolor(2, 2);
            if (!$sourceImage instanceof GdImage || !imagejpeg($sourceImage, $sourcePath, 90)) {
                throw new RuntimeException('The JPEG fixture could not be created.');
            }
            imagedestroy($sourceImage);
            $sourceSize = filesize($sourcePath);
            $sourceHash = hash_file('sha256', $sourcePath);
            if (!is_int($sourceSize) || !is_string($sourceHash)) {
                throw new RuntimeException('The JPEG fixture metadata could not be read.');
            }
            $pdo->prepare(
                "UPDATE media_assets SET content_sha256=:hash, byte_size=:bytes,
                    scan_status='CLEAN', moderation_status='APPROVED' WHERE id=:id"
            )->execute(['hash' => $sourceHash, 'bytes' => $sourceSize, 'id' => $assetId]);
            try {
                $renditions = new MediaRenditionService($pdo, $sessions, $authorization, $renditionRoot);
                if ($renditions->createPublicRendition($ownerMfaSession->sessionToken, $assetId, $mfaNow) !== null) {
                    throw new RuntimeException('A profile owner with reviewer permissions must not create a public rendition for their own media.');
                }
                $renditionCount = $pdo->prepare('SELECT COUNT(*) FROM media_renditions WHERE asset_id=:asset');
                $renditionCount->execute(['asset' => $assetId]);
                if ((int) $renditionCount->fetchColumn() !== 0) {
                    throw new RuntimeException('Rejected owner self-service must not persist a public media rendition.');
                }
            } finally {
                @unlink($sourcePath);
                foreach (glob($renditionRoot . '/public-renditions/*') ?: [] as $generatedFile) {
                    @unlink($generatedFile);
                }
                @rmdir($renditionRoot . '/public-renditions');
                @rmdir($sourceDirectory);
                @rmdir($renditionRoot);
            }

            // Build a fully eligible publication fixture; only the owner-separation rule should block publication.
            $consent->grant($ownerSession->sessionToken, $profileId, ProfileConsentService::CURRENT_CONSENT_VERSION);
            $pdo->prepare(
                "UPDATE companion_profiles SET lifecycle_state='APPROVED', jurisdiction_status='APPROVED'
                 WHERE id=:profile"
            )->execute(['profile' => $profileId]);
            $pdo->prepare(
                "UPDATE companion_profile_revisions SET moderation_status='APPROVED' WHERE id=:revision"
            )->execute(['revision' => $revisionId]);
            $pdo->prepare(
                'UPDATE companion_profile_media SET approved_at=:approved WHERE profile_id=:profile AND revision_id=:revision'
            )->execute(['approved' => $mfaDate, 'profile' => $profileId, 'revision' => $revisionId]);
            foreach (['AGE', 'IDENTITY'] as $verificationType) {
                $pdo->prepare(
                    'INSERT INTO verification_cases
                     (id, user_id, verification_type, status, provider, assurance_level, expires_at, reviewed_by, created_at, updated_at)
                     VALUES (:id, :user, :type, \'PASSED\', \'test-fixture\', \'HIGH\', :expires, :reviewer, :created, :updated)'
                )->execute([
                    'id' => sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6))),
                    'user' => $userIds[0],
                    'type' => $verificationType,
                    'expires' => gmdate('Y-m-d H:i:s', $mfaNow + 3600),
                    'reviewer' => $userIds[1],
                    'created' => $mfaDate,
                    'updated' => $mfaDate,
                ]);
            }
            $pdo->prepare(
                'INSERT INTO media_renditions
                 (id, asset_id, rendition_key, rendition_type, detected_mime, content_sha256, byte_size, width, height, created_at)
                 VALUES (:id, :asset, :key, \'PUBLIC\', \'image/jpeg\', :hash, 100, 2, 2, :created)'
            )->execute([
                'id' => sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6))),
                'asset' => $assetId,
                'key' => 'public-renditions/test-fixture.jpg',
                'hash' => str_repeat('b', 64),
                'created' => $mfaDate,
            ]);
            $publicationService = new ProfilePublicationService($pdo, $sessions, $authorization);
            if ($publicationService->publish($ownerMfaSession->sessionToken, $profileId, $mfaNow)) {
                throw new RuntimeException('A profile owner must not perform the final publication action even when every publication gate is satisfied.');
            }
            $publicationCount = $pdo->prepare(
                "SELECT COUNT(*) FROM companion_profile_publications
                 WHERE profile_id=:profile AND action='PUBLISH'"
            );
            $publicationCount->execute(['profile' => $profileId]);
            if ((int) $publicationCount->fetchColumn() !== 0) {
                throw new RuntimeException('Owner self-publication must not append a publication event.');
            }

            $events = $pdo->prepare('SELECT COUNT(*) FROM media_rights_events WHERE grant_id=:grant');
            $events->execute(['grant' => $grantId]);
            if ((int) $events->fetchColumn() !== 1) {
                throw new RuntimeException('Granting media rights must append an audit event.');
            }
            if (!$consent->grant($ownerSession->sessionToken, $profileId, ProfileConsentService::CURRENT_CONSENT_VERSION)) {
                throw new RuntimeException('The owner should be able to re-grant the current consent version.');
            }
            $publishState = $pdo->prepare(
                "UPDATE companion_profiles SET lifecycle_state='PUBLISHED' WHERE id=:profile"
            );
            $publishState->execute(['profile' => $profileId]);
            if (!$rights->revoke($ownerSession->sessionToken, $grantId, 'OWNER_WITHDREW_PERMISSION')) {
                throw new RuntimeException('The media-rights subject should be able to revoke their own grant.');
            }
            $events->execute(['grant' => $grantId]);
            if ((int) $events->fetchColumn() !== 2) {
                throw new RuntimeException('Revoking media rights must append an audit event.');
            }
            $suspended = $pdo->prepare('SELECT lifecycle_state FROM companion_profiles WHERE id=:profile');
            $suspended->execute(['profile' => $profileId]);
            if ($suspended->fetchColumn() !== 'SUSPENDED') {
                throw new RuntimeException('Revoking media rights must immediately suspend a linked published profile.');
            }
            $unpublish = $pdo->prepare(
                "SELECT COUNT(*) FROM companion_profile_publications
                 WHERE profile_id=:profile AND action='UNPUBLISH' AND reason_code='MEDIA_RIGHTS_REVOKED'"
            );
            $unpublish->execute(['profile' => $profileId]);
            if ((int) $unpublish->fetchColumn() !== 1) {
                throw new RuntimeException('Media-rights revocation must append a publication unpublish event.');
            }
        } catch (Throwable $exception) {
            throw new RuntimeException('Profile integration stage [' . $stage . ']: ' . $exception->getMessage(), 0, $exception);
        } finally {
            $profileMigration->down($pdo);
            $webauthnMigration = require dirname(__DIR__, 2) . '/database/migrations/20261211080000_create_webauthn_credentials.php';
            $webauthnMigration->down($pdo);
            $identityMigration->down($pdo);
        }
    },
];
