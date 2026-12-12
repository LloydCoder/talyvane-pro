<?php

declare(strict_types=1);

namespace Talyvane\Companion\Media;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class MediaReviewService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /** @return list<array<string, string|int>>|null */
    public function queue(string $reviewerSessionToken, int $limit = 25, ?int $now = null): ?array
    {
        $now ??= time();
        $limit = max(1, min(50, $limit));
        $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
        if ($reviewer === null) {
            return null;
        }
        $global = $this->authorization->allows(
            $reviewer->userId,
            'profile.media.review',
            [],
            $reviewer->authLevel
        );
        if (!$global) {
            $scope = $this->pdo->prepare(
                "SELECT COUNT(*) FROM user_roles ur
                 INNER JOIN roles r ON r.id=ur.role_id
                 WHERE ur.user_id=:user AND r.role_slug='profile_moderator'
                   AND ur.scope_type='case' AND ur.scope_id IS NOT NULL"
            );
            $scope->execute(['user' => $reviewer->userId]);
            if ((int) $scope->fetchColumn() < 1) {
                return null;
            }
        }
        $sql = "SELECT a.id AS asset_id, a.scan_status, a.moderation_status, a.byte_size,
                       a.width, a.height, p.slug, p.display_name, pm.alt_text, c.id AS case_id,
                       c.assigned_reviewer_id, c.opened_at
                FROM media_assets a
                INNER JOIN companion_profile_media pm ON pm.asset_id=a.id
                INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id AND g.subject_user_id=a.uploader_user_id
                INNER JOIN companion_profiles p ON p.id=pm.profile_id AND p.current_revision_id=pm.revision_id
                INNER JOIN profile_moderation_cases c ON c.revision_id=pm.revision_id
                WHERE c.status IN ('OPEN', 'IN_REVIEW')
                  AND a.retention_status='ACTIVE'
                  AND a.moderation_status='PENDING'
                  AND g.purpose='PROFILE_PUBLICATION' AND g.revoked_at IS NULL
                  AND (g.expires_at IS NULL OR g.expires_at > UTC_TIMESTAMP())
                  AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
                  AND a.scan_status IN ('PENDING', 'CLEAN')
                  AND p.owner_user_id <> :reviewer_owner";
        if (!$global) {
            $sql .= " AND c.assigned_reviewer_id=:reviewer";
        }
        $sql .= " ORDER BY c.opened_at ASC, a.created_at ASC LIMIT :limit";
        $query = $this->pdo->prepare($sql);
        $query->bindValue('reviewer_owner', $reviewer->userId);
        if (!$global) {
            $query->bindValue('reviewer', $reviewer->userId);
        }
        $query->bindValue('limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $items = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_string($row['assigned_reviewer_id'])
                && !hash_equals($row['assigned_reviewer_id'], $reviewer->userId)) {
                continue;
            }
            if (!$this->authorization->allows(
                $reviewer->userId,
                'profile.media.review',
                ['case_id' => (string) $row['case_id']],
                $reviewer->authLevel
            )) {
                continue;
            }
            $items[] = [
                'asset_id' => (string) $row['asset_id'],
                'case_id' => (string) $row['case_id'],
                'profile_slug' => (string) $row['slug'],
                'display_name' => (string) $row['display_name'],
                'alt_text' => (string) $row['alt_text'],
                'scan_status' => (string) $row['scan_status'],
                'moderation_status' => (string) $row['moderation_status'],
                'byte_size' => (int) $row['byte_size'],
                'width' => (int) $row['width'],
                'height' => (int) $row['height'],
            ];
        }
        return $items;
    }

    public function recordScanResult(
        string $reviewerSessionToken,
        string $assetId,
        string $result,
        string $reasonCode,
        ?int $now = null,
    ): bool {
        if (!in_array($result, ['CLEAN', 'REJECTED'], true)
            || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            return false;
        }
        $now ??= time();
        $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
        if ($reviewer === null) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $asset = $this->pdo->prepare(
                'SELECT scan_status FROM media_assets WHERE id=:id FOR UPDATE'
            );
            $asset->execute(['id' => $assetId]);
            $status = $asset->fetchColumn();
            $case = $this->activeCaseForAsset($assetId, $now);
            $caseId = is_array($case) ? (string) $case['id'] : null;
            $resource = is_string($caseId) ? ['case_id' => $caseId] : [];
            if ($status !== 'PENDING' || !is_string($caseId)
                || hash_equals((string) $case['owner_user_id'], $reviewer->userId)
                || (is_string($case['assigned_reviewer_id'])
                    && !hash_equals($case['assigned_reviewer_id'], $reviewer->userId))
                || !$this->authorization->allows(
                $reviewer->userId,
                'profile.media.review',
                $resource,
                $reviewer->authLevel
            )) {
                $this->pdo->rollBack();
                return false;
            }
            $update = $this->pdo->prepare(
                'UPDATE media_assets SET scan_status=:status, scanned_at=:scanned WHERE id=:id'
            );
            $update->execute([
                'status' => $result,
                'scanned' => gmdate('Y-m-d H:i:s', $now),
                'id' => $assetId,
            ]);
            $event = $this->pdo->prepare(
                'INSERT INTO media_review_events (asset_id, actor_user_id, event_type, reason_code, created_at)
                 VALUES (:asset, :actor, :event, :reason, :created)'
            );
            $event->execute([
                'asset' => $assetId,
                'actor' => $reviewer->userId,
                'event' => 'SCAN_' . $result,
                'reason' => $reasonCode,
                'created' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function approve(string $reviewerSessionToken, string $assetId, string $reasonCode, ?int $now = null): bool
    {
        if (preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            return false;
        }
        $now ??= time();
        $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
        if ($reviewer === null) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $asset = $this->pdo->prepare(
                'SELECT scan_status, moderation_status FROM media_assets WHERE id=:id FOR UPDATE'
            );
            $asset->execute(['id' => $assetId]);
            $row = $asset->fetch();
            $case = $this->activeCaseForAsset($assetId, $now);
            $caseId = is_array($case) ? (string) $case['id'] : null;
            $resource = is_string($caseId) ? ['case_id' => $caseId] : [];
            if (!is_array($row) || !is_string($caseId)
                || hash_equals((string) $case['owner_user_id'], $reviewer->userId)
                || (is_string($case['assigned_reviewer_id'])
                    && !hash_equals($case['assigned_reviewer_id'], $reviewer->userId))
                || $row['scan_status'] !== 'CLEAN' || $row['moderation_status'] !== 'PENDING'
                || !$this->authorization->allows($reviewer->userId, 'profile.media.review', $resource, $reviewer->authLevel)) {
                $this->pdo->rollBack();
                return false;
            }

            $rights = $this->pdo->prepare(
                "SELECT COUNT(*) FROM media_rights_grants g
                 INNER JOIN media_assets a ON a.id=g.asset_id AND a.uploader_user_id=g.subject_user_id
                 WHERE g.asset_id=:asset AND g.revoked_at IS NULL
                   AND (g.expires_at IS NULL OR g.expires_at > :now)
                   AND g.purpose='PROFILE_PUBLICATION'
                   AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))"
            );
            $rights->execute(['asset' => $assetId, 'now' => gmdate('Y-m-d H:i:s', $now)]);
            if ((int) $rights->fetchColumn() < 1) {
                $this->pdo->rollBack();
                return false;
            }

            $decisionAt = new DateTimeImmutable('@' . $now);
            $policies = new JurisdictionPolicyService($this->pdo);
            $profileDecision = $policies->evaluate((string) $case['country_code'], 'PROFILE_PUBLICATION', $decisionAt);
            $mediaDecision = $policies->evaluate((string) $case['country_code'], 'MEDIA_PUBLICATION', $decisionAt);
            if ($profileDecision['allowed'] !== true || $mediaDecision['allowed'] !== true) {
                $this->pdo->rollBack();
                return false;
            }

            $update = $this->pdo->prepare(
                "UPDATE media_assets SET moderation_status='APPROVED' WHERE id=:id AND scan_status='CLEAN'"
            );
            $update->execute(['id' => $assetId]);
            $association = $this->pdo->prepare(
                'UPDATE companion_profile_media SET approved_at=:approved WHERE asset_id=:asset AND approved_at IS NULL'
            );
            $association->execute(['approved' => gmdate('Y-m-d H:i:s', $now), 'asset' => $assetId]);
            $event = $this->pdo->prepare(
                "INSERT INTO media_review_events (asset_id, actor_user_id, event_type, reason_code, created_at)
                 VALUES (:asset, :actor, 'MEDIA_APPROVED', :reason, :created)"
            );
            $event->execute([
                'asset' => $assetId,
                'actor' => $reviewer->userId,
                'reason' => $reasonCode,
                'created' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array{id:string,owner_user_id:string,assigned_reviewer_id:?string}|null */
    private function activeCaseForAsset(string $assetId, int $now): ?array
    {
        $query = $this->pdo->prepare(
            "SELECT c.id, c.assigned_reviewer_id, p.owner_user_id, p.country_code FROM profile_moderation_cases c
             INNER JOIN companion_profile_media pm ON pm.revision_id=c.revision_id
             INNER JOIN companion_profiles p ON p.id=pm.profile_id AND p.current_revision_id=pm.revision_id
             INNER JOIN media_rights_grants g ON g.id=pm.rights_grant_id
             WHERE pm.asset_id=:asset AND g.purpose='PROFILE_PUBLICATION'
               AND g.revoked_at IS NULL AND (g.expires_at IS NULL OR g.expires_at > :now)
               AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
               AND c.status IN ('OPEN', 'IN_REVIEW')
             ORDER BY opened_at DESC LIMIT 1"
        );
        $query->execute(['asset' => $assetId, 'now' => gmdate('Y-m-d H:i:s', $now)]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) && is_string($row['id']) && is_string($row['owner_user_id'])
            ? [
                'id' => $row['id'],
                'owner_user_id' => $row['owner_user_id'],
                'assigned_reviewer_id' => is_string($row['assigned_reviewer_id']) ? $row['assigned_reviewer_id'] : null,
                'country_code' => (string) $row['country_code'],
            ]
            : null;
    }
}
