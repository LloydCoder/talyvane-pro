<?php

declare(strict_types=1);

namespace Talyvane\Companion\Media;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class MediaReviewService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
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
            $caseId = $this->activeCaseForAsset($assetId);
            $resource = is_string($caseId) ? ['case_id' => $caseId] : [];
            if ($status !== 'PENDING' || !$this->authorization->allows(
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
            $caseId = $this->activeCaseForAsset($assetId);
            $resource = is_string($caseId) ? ['case_id' => $caseId] : [];
            if (!is_array($row) || $row['scan_status'] !== 'CLEAN' || $row['moderation_status'] !== 'PENDING'
                || !$this->authorization->allows($reviewer->userId, 'profile.media.review', $resource, $reviewer->authLevel)) {
                $this->pdo->rollBack();
                return false;
            }

            $rights = $this->pdo->prepare(
                "SELECT COUNT(*) FROM media_rights_grants
                 WHERE asset_id=:asset AND revoked_at IS NULL
                   AND (expires_at IS NULL OR expires_at > :now)
                   AND JSON_CONTAINS(channels_json, JSON_QUOTE('PUBLIC_PROFILE'))"
            );
            $rights->execute(['asset' => $assetId, 'now' => gmdate('Y-m-d H:i:s', $now)]);
            if ((int) $rights->fetchColumn() < 1) {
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

    private function activeCaseForAsset(string $assetId): ?string
    {
        $query = $this->pdo->prepare(
            "SELECT id FROM profile_moderation_cases
             WHERE revision_id IN (
                 SELECT revision_id FROM companion_profile_media WHERE asset_id=:asset
             ) AND status IN ('OPEN', 'IN_REVIEW')
             ORDER BY opened_at DESC LIMIT 1"
        );
        $query->execute(['asset' => $assetId]);
        $caseId = $query->fetchColumn();
        return is_string($caseId) ? $caseId : null;
    }
}
