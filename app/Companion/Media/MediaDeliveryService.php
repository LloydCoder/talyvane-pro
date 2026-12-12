<?php

declare(strict_types=1);

namespace Talyvane\Companion\Media;

use DateTimeImmutable;
use PDO;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class MediaDeliveryService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $storageRoot,
    ) {
    }

    /** @return array{body:string,mime:string}|null */
    public function readPublishedRendition(string $renditionId, ?int $now = null): ?array
    {
        if (preg_match('/\A[a-f0-9-]{36}\z/iD', $renditionId) !== 1) {
            return null;
        }
        $now ??= time();
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $query = $this->pdo->prepare(
            "SELECT rd.rendition_key, rd.detected_mime, rd.content_sha256, rd.byte_size, r.content_hash, r.snapshot_json, p.country_code
             FROM media_renditions rd
             INNER JOIN media_assets a ON a.id=rd.asset_id
             INNER JOIN companion_profile_media pm ON pm.asset_id=a.id
             INNER JOIN companion_profiles p ON p.id=pm.profile_id AND p.current_revision_id=pm.revision_id
             INNER JOIN companion_profile_revisions r ON r.id=p.current_revision_id AND r.moderation_status='APPROVED'
             INNER JOIN users u ON u.id=p.owner_user_id AND u.status='ACTIVE' AND u.email_verified_at IS NOT NULL
             INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id AND g.subject_user_id=p.owner_user_id
             AND g.purpose='PROFILE_PUBLICATION' AND a.uploader_user_id=p.owner_user_id
             WHERE rd.id=:id AND rd.rendition_type='PUBLIC' AND rd.revoked_at IS NULL
               AND p.lifecycle_state='PUBLISHED' AND p.published_at IS NOT NULL AND p.jurisdiction_status='APPROVED'
               AND p.publication_consent_at IS NOT NULL AND p.publication_consent_revoked_at IS NULL
               AND JSON_VALID(r.snapshot_json)=1
               AND a.scan_status='CLEAN' AND a.moderation_status='APPROVED' AND a.retention_status='ACTIVE'
               AND pm.approved_at IS NOT NULL
               AND (g.revoked_at IS NULL OR g.revoked_at > :rights_revoked)
               AND (g.expires_at IS NULL OR g.expires_at > :rights_now)
               AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
               AND EXISTS (SELECT 1 FROM verification_cases v
                   WHERE v.id=(SELECT v2.id FROM verification_cases v2 WHERE v2.user_id=p.owner_user_id
                       AND v2.verification_type='AGE' ORDER BY v2.created_at DESC, v2.id DESC LIMIT 1)
                     AND v.status='PASSED' AND v.expires_at > :age_now)
               AND EXISTS (SELECT 1 FROM verification_cases v
                   WHERE v.id=(SELECT v2.id FROM verification_cases v2 WHERE v2.user_id=p.owner_user_id
                       AND v2.verification_type='IDENTITY' ORDER BY v2.created_at DESC, v2.id DESC LIMIT 1)
                     AND v.status='PASSED' AND v.expires_at > :identity_now)
             LIMIT 1"
        );
        $query->execute([
            'id' => $renditionId,
            'rights_now' => $timestamp,
            'rights_revoked' => $timestamp,
            'age_now' => $timestamp,
            'identity_now' => $timestamp,
        ]);
        $row = $query->fetch();
        if (!is_array($row) || $row['detected_mime'] !== 'image/jpeg'
            || !is_string($row['content_sha256']) || !is_string($row['content_hash']) || !is_string($row['snapshot_json'])
            || !hash_equals((string) $row['content_hash'], hash('sha256', (string) $row['snapshot_json']))
            || (int) $row['byte_size'] < 1 || (int) $row['byte_size'] > MediaUploadPolicy::MAX_BYTES) {
            return null;
        }

        $policyEvaluator = new JurisdictionPolicyService($this->pdo);
        $decisionAt = new DateTimeImmutable('@' . $now);
        $profilePublication = $policyEvaluator->evaluate((string) $row['country_code'], 'PROFILE_PUBLICATION', $decisionAt);
        $mediaPublication = $policyEvaluator->evaluate((string) $row['country_code'], 'MEDIA_PUBLICATION', $decisionAt);
        if ($profilePublication['allowed'] !== true || $mediaPublication['allowed'] !== true) {
            return null;
        }

        $root = realpath($this->storageRoot);
        $path = realpath(rtrim($this->storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $row['rendition_key']);
        if (!is_string($root) || !is_string($path)
            || !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            || !is_file($path)) {
            return null;
        }
        $body = file_get_contents($path);
        if (!is_string($body) || strlen($body) !== (int) $row['byte_size']
            || !hash_equals((string) $row['content_sha256'], hash('sha256', $body))) {
            return null;
        }

        return ['body' => $body, 'mime' => 'image/jpeg'];
    }
}
