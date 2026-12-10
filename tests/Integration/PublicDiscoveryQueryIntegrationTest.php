<?php

declare(strict_types=1);

use Talyvane\Companion\Discovery\PublicDiscoveryFilters;
use Talyvane\Companion\Discovery\PublicDiscoveryQueryService;
use Talyvane\Companion\Media\MediaDeliveryService;
use Talyvane\Companion\Profile\PublicProfileQueryService;
use Talyvane\Core\Database\MigrationRunner;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'public discovery returns only eligible public snapshot fields and immediately rechecks media rights' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();

        $uuid = static function (): string {
            $hex = bin2hex(random_bytes(16));
            return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3)
                . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
        };
        $now = time();
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $expiry = gmdate('Y-m-d H:i:s', $now + 86400);
        $userId = $uuid();
        $profileId = $uuid();
        $revisionId = $uuid();
        $ageCaseId = $uuid();
        $identityCaseId = $uuid();
        $assetId = $uuid();
        $rightsId = $uuid();
        $renditionId = $uuid();
        $profileMediaId = $uuid();
        $slug = 'discovery-' . bin2hex(random_bytes(5));
        $email = $slug . '@example.test';
        $snapshot = json_encode([
            'display_name' => 'Discovery Test Profile',
            'headline' => 'Jazz and fine dining companion',
            'biography' => 'A safe public test biography.',
            'region_label' => 'Central District',
            'country_code' => 'NG',
            'private_search_marker' => 'phase-five-private-sentinel',
        ], JSON_THROW_ON_ERROR);
        $snapshotHash = hash('sha256', $snapshot);
        $bytes = 'synthetic-jpeg-fixture-bytes';
        $bytesHash = hash('sha256', $bytes);
        $storageRoot = sys_get_temp_dir() . '/talyvane-discovery-' . bin2hex(random_bytes(6));
        $renditionKey = 'public/' . $renditionId . '.jpg';
        mkdir($storageRoot . '/public', 0700, true);
        file_put_contents($storageRoot . '/' . $renditionKey, $bytes, LOCK_EX);

        try {
            $user = $pdo->prepare(
                "INSERT INTO users (id,email,email_normalized,password_hash,status,email_verified_at,created_at,updated_at)
                 VALUES (:id,:email,:normalized,:password,'ACTIVE',:verified,:created,:updated)"
            );
            $user->execute([
                'id' => $userId, 'email' => $email, 'normalized' => $email,
                'password' => password_hash('integration-test-only', PASSWORD_DEFAULT),
                'verified' => $timestamp, 'created' => $timestamp, 'updated' => $timestamp,
            ]);

            $verification = $pdo->prepare(
                "INSERT INTO verification_cases (id,user_id,verification_type,status,provider,assurance_level,expires_at,created_at,updated_at)
                 VALUES (:id,:user,:type,'PASSED','integration-test',:assurance,:expires,:created,:updated)"
            );
            $verification->execute(['id' => $ageCaseId, 'user' => $userId, 'type' => 'AGE', 'assurance' => 'AGE_18_PLUS', 'expires' => $expiry, 'created' => $timestamp, 'updated' => $timestamp]);
            $verification->execute(['id' => $identityCaseId, 'user' => $userId, 'type' => 'IDENTITY', 'assurance' => 'IDENTITY_VERIFIED', 'expires' => $expiry, 'created' => $timestamp, 'updated' => $timestamp]);

            $profile = $pdo->prepare(
                "INSERT INTO companion_profiles
                 (id,owner_user_id,slug,lifecycle_state,display_name,headline,biography,region_label,country_code,
                  publication_consent_at,jurisdiction_status,created_at,updated_at,submitted_at,published_at)
                 VALUES (:id,:owner,:slug,'PUBLISHED','Discovery Test Profile','Jazz and fine dining companion',
                  'A safe public test biography.','Central District','NG',:consent,'APPROVED',:created,:updated,:submitted,:published)"
            );
            $profile->execute([
                'id' => $profileId, 'owner' => $userId, 'slug' => $slug, 'consent' => $timestamp,
                'created' => $timestamp, 'updated' => $timestamp, 'submitted' => $timestamp, 'published' => $timestamp,
            ]);
            $revision = $pdo->prepare(
                "INSERT INTO companion_profile_revisions
                 (id,profile_id,revision_number,snapshot_json,content_hash,submitted_by,submitted_at,moderation_status)
                 VALUES (:id,:profile,1,:snapshot,:hash,:submitter,:submitted,'APPROVED')"
            );
            $revision->execute([
                'id' => $revisionId, 'profile' => $profileId, 'snapshot' => $snapshot,
                'hash' => $snapshotHash, 'submitter' => $userId, 'submitted' => $timestamp,
            ]);
            $pdo->prepare('UPDATE companion_profiles SET current_revision_id=:revision WHERE id=:profile')
                ->execute(['revision' => $revisionId, 'profile' => $profileId]);

            $category = $pdo->prepare(
                "INSERT INTO companion_categories (category_key,label,jurisdiction_code,is_active,sort_order)
                 VALUES ('DINNER_DATES','Dinner Dates','NG',1,10)"
            );
            $category->execute();
            $categoryId = (int) $pdo->lastInsertId();
            $pdo->prepare(
                "INSERT INTO companion_profile_categories (profile_id,category_id,consented_at,approved_by,approved_at)
                 VALUES (:profile,:category,:consent,:approver,:approved)"
            )->execute(['profile' => $profileId, 'category' => $categoryId, 'consent' => $timestamp, 'approver' => $userId, 'approved' => $timestamp]);

            $pdo->prepare(
                "INSERT INTO media_assets
                 (id,uploader_user_id,storage_key,content_sha256,detected_mime,byte_size,width,height,scan_status,moderation_status,retention_status,created_at,scanned_at)
                 VALUES (:id,:uploader,:storage,:hash,'image/jpeg',:bytes,320,400,'CLEAN','APPROVED','ACTIVE',:created,:scanned)"
            )->execute([
                'id' => $assetId, 'uploader' => $userId, 'storage' => 'test/' . $assetId,
                'hash' => $bytesHash, 'bytes' => strlen($bytes), 'created' => $timestamp, 'scanned' => $timestamp,
            ]);
            $pdo->prepare(
                "INSERT INTO media_rights_grants
                 (id,asset_id,subject_user_id,granted_by,purpose,channels_json,granted_at)
                 VALUES (:id,:asset,:subject,:grantor,'PROFILE_PUBLICATION',:channels,:granted)"
            )->execute([
                'id' => $rightsId, 'asset' => $assetId, 'subject' => $userId, 'grantor' => $userId,
                'channels' => json_encode(['PUBLIC_PROFILE'], JSON_THROW_ON_ERROR), 'granted' => $timestamp,
            ]);
            $pdo->prepare(
                "INSERT INTO media_renditions
                 (id,asset_id,rendition_key,rendition_type,detected_mime,content_sha256,byte_size,width,height,created_at)
                 VALUES (:id,:asset,:key,'PUBLIC','image/jpeg',:hash,:bytes,320,400,:created)"
            )->execute([
                'id' => $renditionId, 'asset' => $assetId, 'key' => $renditionKey,
                'hash' => $bytesHash, 'bytes' => strlen($bytes), 'created' => $timestamp,
            ]);
            $pdo->prepare(
                "INSERT INTO companion_profile_media
                 (id,profile_id,revision_id,asset_id,rights_grant_id,sort_order,alt_text,is_cover,approved_at,created_at)
                 VALUES (:id,:profile,:revision,:asset,:rights,1,'Approved profile image',1,:approved,:created)"
            )->execute([
                'id' => $profileMediaId, 'profile' => $profileId, 'revision' => $revisionId,
                'asset' => $assetId, 'rights' => $rightsId, 'approved' => $timestamp, 'created' => $timestamp,
            ]);

            $diagnosticQuery = $pdo->prepare(
                "SELECT p.lifecycle_state,p.jurisdiction_status,p.publication_consent_at,p.publication_consent_revoked_at,p.published_at,
                        u.status AS user_status,u.email_verified_at,r.moderation_status,JSON_VALID(r.snapshot_json) AS json_valid,
                        r.content_hash,SHA2(r.snapshot_json,256) AS db_hash,
                        (SELECT v.status FROM verification_cases v WHERE v.user_id=p.owner_user_id AND v.verification_type='AGE' ORDER BY v.created_at DESC,v.id DESC LIMIT 1) AS age_status,
                        (SELECT v.expires_at FROM verification_cases v WHERE v.user_id=p.owner_user_id AND v.verification_type='AGE' ORDER BY v.created_at DESC,v.id DESC LIMIT 1) AS age_expiry,
                        (SELECT v.status FROM verification_cases v WHERE v.user_id=p.owner_user_id AND v.verification_type='IDENTITY' ORDER BY v.created_at DESC,v.id DESC LIMIT 1) AS identity_status,
                        (SELECT v.expires_at FROM verification_cases v WHERE v.user_id=p.owner_user_id AND v.verification_type='IDENTITY' ORDER BY v.created_at DESC,v.id DESC LIMIT 1) AS identity_expiry,
                        (SELECT COUNT(*) FROM companion_profile_media pm WHERE pm.profile_id=p.id AND pm.revision_id=p.current_revision_id) AS media_count,
                        (SELECT COUNT(*) FROM companion_profile_media pm
                         INNER JOIN media_assets a ON a.id=pm.asset_id INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id
                         WHERE pm.profile_id=p.id AND pm.revision_id=p.current_revision_id AND pm.approved_at IS NOT NULL
                           AND a.scan_status='CLEAN' AND a.moderation_status='APPROVED' AND a.retention_status='ACTIVE'
                           AND a.uploader_user_id=p.owner_user_id AND g.subject_user_id=p.owner_user_id
                           AND g.purpose='PROFILE_PUBLICATION' AND g.revoked_at IS NULL
                           AND (g.expires_at IS NULL OR g.expires_at>:rights_now)
                           AND JSON_CONTAINS(g.channels_json,JSON_QUOTE('PUBLIC_PROFILE'))
                           AND EXISTS (SELECT 1 FROM media_renditions rd WHERE rd.asset_id=a.id AND rd.rendition_type='PUBLIC' AND rd.revoked_at IS NULL)) AS eligible_media
                 FROM companion_profiles p INNER JOIN users u ON u.id=p.owner_user_id
                 INNER JOIN companion_profile_revisions r ON r.id=p.current_revision_id WHERE p.id=:profile"
            );
            $diagnosticQuery->execute(['rights_now' => $timestamp, 'profile' => $profileId]);
            $diagnostic = $diagnosticQuery->fetch();
            $searchDebugQuery = $pdo->prepare(
                "SELECT JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,'$.display_name')) AS display_name,
                        JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,'$.headline')) AS headline,
                        JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,'$.biography')) AS biography,
                        JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,'$.headline')) LIKE '%jazz%' AS headline_matches
                 FROM companion_profile_revisions WHERE id=:revision"
            );
            $searchDebugQuery->execute(['revision' => $revisionId]);
            $searchDebug = $searchDebugQuery->fetch();
            $discovery = new PublicDiscoveryQueryService($pdo);
            $unfilteredDebug = $discovery->search(PublicDiscoveryFilters::fromQuery([]), $now);
            $profileQuery = new PublicProfileQueryService($pdo);
            $delivery = new MediaDeliveryService($pdo, $storageRoot);

            $listing = $discovery->search(PublicDiscoveryFilters::fromQuery(['q' => 'jazz']), $now);
            if ($listing['total'] !== 1 || count($listing['items']) !== 1
                || $listing['items'][0]['slug'] !== $slug
                || $listing['items'][0]['category'] !== 'DINNER_DATES') {
                throw new RuntimeException('Public discovery must return the eligible profile and its approved category: ' . json_encode(['listing' => $listing, 'diagnostic' => $diagnostic, 'unfiltered' => $unfilteredDebug, 'search_debug' => $searchDebug], JSON_THROW_ON_ERROR));
            }
            if (str_contains(json_encode($listing, JSON_THROW_ON_ERROR), 'phase-five-private-sentinel')
                || $discovery->search(PublicDiscoveryFilters::fromQuery(['q' => 'phase-five-private-sentinel']), $now)['total'] !== 0) {
                throw new RuntimeException('Search and public projections must not expose non-public snapshot fields.');
            }
            if ($discovery->search(PublicDiscoveryFilters::fromQuery(['q' => 'jazz', 'page' => '2']), $now)['items'] !== []) {
                throw new RuntimeException('Pagination must not repeat first-page results.');
            }
            if ($discovery->search(PublicDiscoveryFilters::fromQuery(['category' => 'DINNER_DATES', 'country' => 'NG', 'region' => 'Central District']), $now)['total'] !== 1) {
                throw new RuntimeException('Approved category, country and broad-region filters must compose safely.');
            }

            $detail = $profileQuery->findPublishedBySlug($slug, $now);
            if (!is_array($detail) || ($detail['categories'][0] ?? null) !== 'DINNER_DATES'
                || ($detail['media'][0]['alt_text'] ?? null) !== 'Approved profile image') {
                throw new RuntimeException('Profile detail must return only approved categories and media.');
            }
            if (!in_array($slug, $discovery->sitemapSlugs(now: $now), true)) {
                throw new RuntimeException('Sitemap must include eligible published profile slugs.');
            }
            $delivered = $delivery->readPublishedRendition($renditionId, $now);
            if (!is_array($delivered) || $delivered['body'] !== $bytes || $delivered['mime'] !== 'image/jpeg') {
                throw new RuntimeException('Public media delivery must return the verified JPEG rendition.');
            }

            $pdo->prepare('UPDATE media_rights_grants SET revoked_at=:revoked WHERE id=:id')
                ->execute(['revoked' => gmdate('Y-m-d H:i:s', $now + 1), 'id' => $rightsId]);
            if ($discovery->search(PublicDiscoveryFilters::fromQuery([]), $now + 2)['total'] !== 0
                || $profileQuery->findPublishedBySlug($slug, $now + 2) !== null
                || $delivery->readPublishedRendition($renditionId, $now + 2) !== null
                || in_array($slug, $discovery->sitemapSlugs(now: $now + 2), true)) {
                throw new RuntimeException('Revoked media rights must immediately remove the profile from discovery, detail, sitemap and delivery.');
            }
        } finally {
            if (is_file($storageRoot . '/' . $renditionKey)) {
                unlink($storageRoot . '/' . $renditionKey);
            }
            if (is_dir($storageRoot . '/public')) {
                rmdir($storageRoot . '/public');
            }
            if (is_dir($storageRoot)) {
                rmdir($storageRoot);
            }
        }
    },
];
