<?php

declare(strict_types=1);

namespace Talyvane\Companion\Discovery;

use PDO;
use Talyvane\Companion\Profile\PublicProfileProjection;

final class PublicDiscoveryQueryService
{
    private const PER_PAGE = 12;

    public function __construct(
        private readonly PDO $pdo,
        private readonly PublicProfileProjection $projection = new PublicProfileProjection(),
    ) {
    }

    /**
     * @return array{items:list<array<string,mixed>>,total:int,page:int,per_page:int,pages:int}
     */
    public function search(PublicDiscoveryFilters $filters, ?int $now = null): array
    {
        $now ??= time();
        [$where, $parameters] = $this->eligibilityWhere($filters, $now);

        $count = $this->pdo->prepare(
            "SELECT COUNT(*) FROM companion_profiles p
             INNER JOIN users u ON u.id=p.owner_user_id
             INNER JOIN companion_profile_revisions r ON r.id=p.current_revision_id
             WHERE {$where}"
        );
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $offset = ($filters->page - 1) * self::PER_PAGE;
        $items = $this->pdo->prepare(
            "SELECT p.slug, p.display_name, p.headline, p.region_label, p.country_code, p.published_at,
                    r.snapshot_json, r.content_hash,
                    (SELECT c.category_key FROM companion_profile_categories pc
                     INNER JOIN companion_categories c ON c.id=pc.category_id
                     WHERE pc.profile_id=p.id AND pc.approved_at IS NOT NULL AND c.is_active=1
                       AND (c.jurisdiction_code IS NULL OR c.jurisdiction_code=p.country_code)
                     ORDER BY c.sort_order ASC, c.id ASC LIMIT 1) AS primary_category,
                    (SELECT rd.id FROM companion_profile_media pm
                     INNER JOIN media_assets a ON a.id=pm.asset_id
                     INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id
                     INNER JOIN media_renditions rd ON rd.asset_id=a.id
                       AND rd.rendition_type='PUBLIC' AND rd.revoked_at IS NULL
                     WHERE pm.profile_id=p.id AND pm.revision_id=p.current_revision_id
                       AND pm.approved_at IS NOT NULL AND a.scan_status='CLEAN'
                       AND a.moderation_status='APPROVED' AND a.retention_status='ACTIVE'
                       AND a.uploader_user_id=p.owner_user_id AND g.subject_user_id=p.owner_user_id
                       AND g.purpose='PROFILE_PUBLICATION' AND (g.revoked_at IS NULL OR g.revoked_at > :cover_revoked_now)
                       AND (g.expires_at IS NULL OR g.expires_at > :cover_rights_now)
                       AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
                     ORDER BY pm.is_cover DESC, pm.sort_order ASC, pm.id ASC LIMIT 1) AS cover_rendition_id,
                    (SELECT pm.alt_text FROM companion_profile_media pm
                     INNER JOIN media_assets a ON a.id=pm.asset_id
                     INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id
                     INNER JOIN media_renditions rd ON rd.asset_id=a.id
                       AND rd.rendition_type='PUBLIC' AND rd.revoked_at IS NULL
                     WHERE pm.profile_id=p.id AND pm.revision_id=p.current_revision_id
                       AND pm.approved_at IS NOT NULL AND a.scan_status='CLEAN'
                       AND a.moderation_status='APPROVED' AND a.retention_status='ACTIVE'
                       AND a.uploader_user_id=p.owner_user_id AND g.subject_user_id=p.owner_user_id
                       AND g.purpose='PROFILE_PUBLICATION' AND (g.revoked_at IS NULL OR g.revoked_at > :cover_alt_revoked_now)
                       AND (g.expires_at IS NULL OR g.expires_at > :cover_alt_rights_now)
                       AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
                     ORDER BY pm.is_cover DESC, pm.sort_order ASC, pm.id ASC LIMIT 1) AS cover_alt_text
             FROM companion_profiles p
             INNER JOIN users u ON u.id=p.owner_user_id
             INNER JOIN companion_profile_revisions r ON r.id=p.current_revision_id
             WHERE {$where}
             ORDER BY p.published_at DESC, p.id DESC
             LIMIT :limit OFFSET :offset"
        );
        $itemsParameters = $parameters + [
            'cover_rights_now' => gmdate('Y-m-d H:i:s', $now),
            'cover_revoked_now' => gmdate('Y-m-d H:i:s', $now),
            'cover_alt_rights_now' => gmdate('Y-m-d H:i:s', $now),
            'cover_alt_revoked_now' => gmdate('Y-m-d H:i:s', $now),
        ];
        foreach ($itemsParameters as $key => $value) {
            $items->bindValue(':' . $key, $value);
        }
        $items->bindValue(':limit', self::PER_PAGE, PDO::PARAM_INT);
        $items->bindValue(':offset', $offset, PDO::PARAM_INT);
        $items->execute();

        $profiles = [];
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_string($row['snapshot_json']) || !is_string($row['content_hash'])
                || !hash_equals($row['content_hash'], hash('sha256', $row['snapshot_json']))) {
                continue;
            }
            $snapshot = json_decode($row['snapshot_json'], true);
            if (!is_array($snapshot)) {
                continue;
            }
            $profile = $this->projection->fromRecord([
                'slug' => $row['slug'],
                'display_name' => $snapshot['display_name'] ?? null,
                'headline' => $snapshot['headline'] ?? null,
                'biography' => $snapshot['biography'] ?? null,
                'region_label' => $snapshot['region_label'] ?? null,
                'country_code' => $snapshot['country_code'] ?? null,
                'published_at' => $row['published_at'],
            ]);
            $profile['category'] = is_string($row['primary_category']) ? $row['primary_category'] : null;
            $profile['cover'] = is_string($row['cover_rendition_id']) ? [
                'url' => '/media/r/' . rawurlencode($row['cover_rendition_id']),
                'alt_text' => is_string($row['cover_alt_text']) ? $row['cover_alt_text'] : '',
            ] : null;
            $profile['badges'] = ['Verified'];
            $profiles[] = $profile;
        }

        return [
            'items' => $profiles,
            'total' => $total,
            'page' => $filters->page,
            'per_page' => self::PER_PAGE,
            'pages' => (int) ceil($total / self::PER_PAGE),
        ];
    }

    /** @return list<string> */
    public function sitemapSlugs(int $limit = 5000, ?int $now = null): array
    {
        $now ??= time();
        $filters = PublicDiscoveryFilters::fromQuery([]);
        [$where, $parameters] = $this->eligibilityWhere($filters, $now);
        $limit = max(1, min(5000, $limit));
        $query = $this->pdo->prepare(
            "SELECT p.slug, r.snapshot_json, r.content_hash FROM companion_profiles p
             INNER JOIN users u ON u.id=p.owner_user_id
             INNER JOIN companion_profile_revisions r ON r.id=p.current_revision_id
             WHERE {$where}
             ORDER BY p.published_at DESC, p.id DESC LIMIT :limit"
        );
        foreach ($parameters as $key => $value) {
            $query->bindValue(':' . $key, $value);
        }
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->execute();

        $slugs = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_string($row['slug']) || !is_string($row['snapshot_json']) || !is_string($row['content_hash'])
                || !hash_equals($row['content_hash'], hash('sha256', $row['snapshot_json']))
                || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $row['slug']) !== 1) {
                continue;
            }
            $slugs[] = $row['slug'];
        }
        return $slugs;
    }

    /** @return array{0:string,1:array<string,string>} */
    private function eligibilityWhere(PublicDiscoveryFilters $filters, int $now): array
    {
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $conditions = [
            "p.lifecycle_state='PUBLISHED'",
            "p.jurisdiction_status='APPROVED'",
            "EXISTS (SELECT 1 FROM jurisdiction_service_policies jp
                WHERE jp.jurisdiction_code=p.country_code AND jp.jurisdiction_level='COUNTRY'
                  AND jp.service_code='PROFILE_PUBLICATION' AND jp.status='APPROVED'
                  AND jp.approved_by IS NOT NULL AND jp.approved_by<>jp.created_by
                  AND jp.legal_evidence_reference IS NOT NULL AND jp.legal_evidence_reference<>''
                  AND jp.effective_from <= :jurisdiction_effective_now
                  AND (jp.effective_until IS NULL OR jp.effective_until > :jurisdiction_until_now)
                  AND jp.evidence_expires_at > :jurisdiction_evidence_now)",
            'p.publication_consent_at IS NOT NULL',
            'p.publication_consent_revoked_at IS NULL',
            'p.published_at IS NOT NULL',
            'JSON_VALID(r.snapshot_json)=1',
            'r.content_hash=SHA2(r.snapshot_json,256)',
            "u.status='ACTIVE'",
            'u.email_verified_at IS NOT NULL',
            "r.moderation_status='APPROVED'",
            "EXISTS (SELECT 1 FROM verification_cases va
                WHERE va.id=(SELECT va2.id FROM verification_cases va2
                    WHERE va2.user_id=p.owner_user_id AND va2.verification_type='AGE'
                    ORDER BY va2.created_at DESC, va2.id DESC LIMIT 1)
                  AND va.status='PASSED' AND va.expires_at > :age_now)",
            "EXISTS (SELECT 1 FROM verification_cases vi
                WHERE vi.id=(SELECT vi2.id FROM verification_cases vi2
                    WHERE vi2.user_id=p.owner_user_id AND vi2.verification_type='IDENTITY'
                    ORDER BY vi2.created_at DESC, vi2.id DESC LIMIT 1)
                  AND vi.status='PASSED' AND vi.expires_at > :identity_now)",
            "EXISTS (SELECT 1 FROM companion_profile_media pm
                WHERE pm.profile_id=p.id AND pm.revision_id=p.current_revision_id)",
            "NOT EXISTS (SELECT 1 FROM companion_profile_media pm
                INNER JOIN media_assets a ON a.id=pm.asset_id
                INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id
                WHERE pm.profile_id=p.id AND pm.revision_id=p.current_revision_id
                  AND NOT (pm.approved_at IS NOT NULL AND a.scan_status='CLEAN'
                    AND a.moderation_status='APPROVED' AND a.retention_status='ACTIVE'
                    AND a.uploader_user_id=p.owner_user_id AND g.subject_user_id=p.owner_user_id
                    AND g.purpose='PROFILE_PUBLICATION' AND (g.revoked_at IS NULL OR g.revoked_at > :rights_revoked_now)
                    AND (g.expires_at IS NULL OR g.expires_at > :rights_now)
                    AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
                    AND EXISTS (SELECT 1 FROM media_renditions rd WHERE rd.asset_id=a.id
                        AND rd.rendition_type='PUBLIC' AND rd.revoked_at IS NULL)))",
        ];
        $parameters = [
            'age_now' => $timestamp,
            'identity_now' => $timestamp,
            'jurisdiction_effective_now' => $timestamp,
            'jurisdiction_until_now' => $timestamp,
            'jurisdiction_evidence_now' => $timestamp,
            'rights_now' => $timestamp,
            'rights_revoked_now' => $timestamp,
        ];

        if ($filters->query !== '') {
            $normalizedSearch = function_exists('mb_strtolower') ? mb_strtolower($filters->query, 'UTF-8') : strtolower($filters->query);
            $search = '%' . addcslashes($normalizedSearch, '\\%_') . '%';
            $conditions[] = "(LOWER(JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json, '$.display_name'))) LIKE :search_name
                OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json, '$.headline'))) LIKE :search_headline
                OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json, '$.biography'))) LIKE :search_biography)";
            $parameters['search_name'] = $search;
            $parameters['search_headline'] = $search;
            $parameters['search_biography'] = $search;
        }
        if ($filters->category !== null) {
            $conditions[] = "EXISTS (SELECT 1 FROM companion_profile_categories pc
                INNER JOIN companion_categories c ON c.id=pc.category_id
                WHERE pc.profile_id=p.id AND pc.approved_at IS NOT NULL
                  AND c.category_key=:category_key AND c.is_active=1
                  AND (c.jurisdiction_code IS NULL OR c.jurisdiction_code=p.country_code))";
            $parameters['category_key'] = $filters->category;
        }
        if ($filters->countryCode !== null) {
            $conditions[] = 'p.country_code=:country_code';
            $parameters['country_code'] = $filters->countryCode;
        }
        if ($filters->region !== '') {
            $conditions[] = 'p.region_label LIKE :region_label';
            $parameters['region_label'] = '%' . addcslashes($filters->region, '\\%_') . '%';
        }

        return [implode(' AND ', $conditions), $parameters];
    }
}
