<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;

final class PublicProfileQueryService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly PublicProfileProjection $projection = new PublicProfileProjection(),
    ) {
    }

    /** @return array<string, mixed>|null */
    public function findPublishedBySlug(string $slug, ?int $now = null): ?array
    {
        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1) {
            return null;
        }
        $now ??= time();
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $query = $this->pdo->prepare(
            "SELECT p.slug, p.display_name, p.headline, p.region_label, p.country_code,
                    p.published_at, r.snapshot_json, r.content_hash, r.moderation_status
             FROM companion_profiles p
             INNER JOIN users u ON u.id=p.owner_user_id
             INNER JOIN companion_profile_revisions r ON r.id=p.current_revision_id
             WHERE p.slug=:slug AND p.lifecycle_state='PUBLISHED'
               AND p.published_at IS NOT NULL AND JSON_VALID(r.snapshot_json)=1
               AND r.content_hash=SHA2(r.snapshot_json,256)
               AND p.jurisdiction_status='APPROVED'
               AND EXISTS (SELECT 1 FROM jurisdiction_service_policies jp
                   WHERE jp.jurisdiction_code=p.country_code AND jp.jurisdiction_level='COUNTRY'
                     AND jp.service_code='PROFILE_PUBLICATION' AND jp.status='APPROVED'
                     AND jp.approved_by IS NOT NULL AND jp.approved_by<>jp.created_by
                     AND jp.legal_evidence_reference IS NOT NULL AND jp.legal_evidence_reference<>''
                     AND jp.effective_from <= :jurisdiction_effective_now
                     AND (jp.effective_until IS NULL OR jp.effective_until > :jurisdiction_until_now)
                     AND jp.evidence_expires_at > :jurisdiction_evidence_now)
               AND p.publication_consent_at IS NOT NULL
               AND p.publication_consent_revoked_at IS NULL
               AND u.status='ACTIVE' AND u.email_verified_at IS NOT NULL
               AND r.moderation_status='APPROVED'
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
        $query->execute(['slug' => $slug, 'age_now' => $timestamp, 'identity_now' => $timestamp, 'jurisdiction_effective_now' => $timestamp, 'jurisdiction_until_now' => $timestamp, 'jurisdiction_evidence_now' => $timestamp]);
        $row = $query->fetch();
        if (!is_array($row) || !is_string($row['snapshot_json'])
            || !is_string($row['content_hash'])
            || !hash_equals($row['content_hash'], hash('sha256', $row['snapshot_json']))) {
            return null;
        }

        $snapshot = json_decode($row['snapshot_json'], true);
        if (!is_array($snapshot)) {
            return null;
        }
        $scalar = $this->projection->fromRecord([
            'slug' => $row['slug'],
            'display_name' => $snapshot['display_name'] ?? null,
            'headline' => $snapshot['headline'] ?? null,
            'biography' => $snapshot['biography'] ?? null,
            'region_label' => $snapshot['region_label'] ?? null,
            'country_code' => $snapshot['country_code'] ?? null,
            'published_at' => $row['published_at'],
        ]);

        $mediaGate = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN a.scan_status='CLEAN' AND a.moderation_status='APPROVED'
                        AND a.retention_status='ACTIVE' AND pm.approved_at IS NOT NULL
                        AND a.uploader_user_id=p.owner_user_id
                        AND g.subject_user_id=p.owner_user_id AND g.purpose='PROFILE_PUBLICATION'
                        AND (g.revoked_at IS NULL OR g.revoked_at > :rights_revoked)
                        AND (g.expires_at IS NULL OR g.expires_at > :rights_expiry)
                        AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
                        AND EXISTS (SELECT 1 FROM media_renditions rd WHERE rd.asset_id=a.id
                            AND rd.revoked_at IS NULL AND rd.rendition_type='PUBLIC')
                        THEN 1 ELSE 0 END) AS eligible
             FROM companion_profile_media pm
             INNER JOIN companion_profiles p ON p.id=pm.profile_id
             INNER JOIN media_assets a ON a.id=pm.asset_id
             INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id
             WHERE pm.profile_id=(SELECT id FROM companion_profiles WHERE slug=:profile_slug)
               AND pm.revision_id=(SELECT current_revision_id FROM companion_profiles WHERE slug=:revision_slug)"
        );
        $mediaGate->execute([
            'rights_expiry' => $timestamp,
            'rights_revoked' => $timestamp,
            'profile_slug' => $slug,
            'revision_slug' => $slug,
        ]);
        $gate = $mediaGate->fetch(PDO::FETCH_ASSOC);
        if (!is_array($gate) || (int) $gate['total'] < 1 || (int) $gate['total'] !== (int) $gate['eligible']) {
            return null;
        }

        $media = $this->pdo->prepare(
            "SELECT pm.alt_text, rd.id AS rendition_id
             FROM companion_profile_media pm
             INNER JOIN media_assets a ON a.id=pm.asset_id
             INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id
             INNER JOIN media_renditions rd ON rd.asset_id=a.id AND rd.revoked_at IS NULL AND rd.rendition_type='PUBLIC'
             WHERE pm.profile_id=(SELECT id FROM companion_profiles WHERE slug=:slug)
               AND pm.revision_id=(SELECT current_revision_id FROM companion_profiles WHERE slug=:slug2)
               AND pm.approved_at IS NOT NULL
               AND a.scan_status='CLEAN' AND a.moderation_status='APPROVED' AND a.retention_status='ACTIVE'
               AND g.subject_user_id=(SELECT owner_user_id FROM companion_profiles WHERE slug=:slug3)
               AND a.uploader_user_id=g.subject_user_id AND g.purpose='PROFILE_PUBLICATION'
               AND (g.revoked_at IS NULL OR g.revoked_at > :media_revoked)
               AND (g.expires_at IS NULL OR g.expires_at > :media_now)
               AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
             ORDER BY pm.is_cover DESC, pm.sort_order ASC"
        );
        $media->execute(['slug' => $slug, 'slug2' => $slug, 'slug3' => $slug, 'media_now' => $timestamp, 'media_revoked' => $timestamp]);
        $items = [];
        foreach ($media->fetchAll() as $item) {
            $items[] = [
                'url' => '/media/r/' . rawurlencode((string) $item['rendition_id']),
                'alt_text' => (string) $item['alt_text'],
            ];
        }
        if ($items === []) {
            return null;
        }

        $categories = $this->pdo->prepare(
            "SELECT c.category_key FROM companion_profile_categories pc
             INNER JOIN companion_categories c ON c.id=pc.category_id AND c.is_active=1
             WHERE pc.profile_id=(SELECT id FROM companion_profiles WHERE slug=:slug)
               AND pc.approved_at IS NOT NULL
               AND (c.jurisdiction_code IS NULL OR c.jurisdiction_code=(SELECT country_code FROM companion_profiles WHERE slug=:category_country_slug))
             ORDER BY c.sort_order ASC"
        );
        $categories->execute(['slug' => $slug, 'category_country_slug' => $slug]);
        $scalar['categories'] = array_map(
            static fn (array $item): string => (string) $item['category_key'],
            $categories->fetchAll()
        );
        $scalar['media'] = $items;

        $badges = $this->pdo->prepare(
            "SELECT b.label FROM companion_profile_badges pb
             INNER JOIN profile_badges b ON b.id=pb.badge_id AND b.is_active=1
             WHERE pb.profile_id=(SELECT id FROM companion_profiles WHERE slug=:slug)
               AND pb.revoked_at IS NULL AND (pb.expires_at IS NULL OR pb.expires_at > :badge_now)
             ORDER BY b.badge_key"
        );
        $badges->execute(['slug' => $slug, 'badge_now' => $timestamp]);
        $scalar['badges'] = ['Verified'];
        foreach ($badges->fetchAll() as $badge) {
            $scalar['badges'][] = (string) $badge['label'];
        }

        return $scalar;
    }
}
