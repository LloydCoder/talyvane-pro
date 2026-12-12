<?php

declare(strict_types=1);

namespace Talyvane\Companion\Media;

use PDO;
use RuntimeException;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class MediaRenditionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        private readonly string $storageRoot,
    ) {
    }

    public function createPublicRendition(string $reviewerSessionToken, string $assetId, ?int $now = null): ?string
    {
        $now ??= time();
        $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
        if ($reviewer === null) {
            return null;
        }

        $query = $this->pdo->prepare(
            "SELECT a.storage_key, a.content_sha256, a.byte_size, a.scan_status, a.moderation_status, a.retention_status
             FROM media_assets a
             WHERE a.id=:id LIMIT 1"
        );
        $query->execute(['id' => $assetId]);
        $asset = $query->fetch();
        if (!is_array($asset) || $asset['scan_status'] !== 'CLEAN'
            || $asset['moderation_status'] !== 'APPROVED' || $asset['retention_status'] !== 'ACTIVE') {
            return null;
        }
        $caseQuery = $this->pdo->prepare(
            "SELECT c.id, c.assigned_reviewer_id
             FROM profile_moderation_cases c
             INNER JOIN companion_profile_media pm ON pm.revision_id=c.revision_id
             INNER JOIN companion_profiles p ON p.id=pm.profile_id AND p.current_revision_id=pm.revision_id
             WHERE pm.asset_id=:asset AND c.status IN ('OPEN', 'IN_REVIEW')
             ORDER BY c.opened_at DESC LIMIT 1"
        );
        $caseQuery->execute(['asset' => $assetId]);
        $case = $caseQuery->fetch(PDO::FETCH_ASSOC);
        if (is_array($case) && is_string($case['assigned_reviewer_id'])
            && !hash_equals($case['assigned_reviewer_id'], $reviewer->userId)) {
            return null;
        }
        $resource = is_array($case) && is_string($case['id']) ? ['case_id' => $case['id']] : [];

        $rights = $this->pdo->prepare(
            "SELECT g.id, g.subject_user_id, p.country_code FROM media_rights_grants g
             INNER JOIN media_assets a ON a.id=g.asset_id AND a.uploader_user_id=g.subject_user_id
             INNER JOIN companion_profile_media pm ON pm.asset_id=g.asset_id AND pm.rights_grant_id=g.id
             INNER JOIN companion_profiles p ON p.id=pm.profile_id
               AND p.owner_user_id=g.subject_user_id AND p.current_revision_id=pm.revision_id
             WHERE g.asset_id=:asset AND g.revoked_at IS NULL
               AND (g.expires_at IS NULL OR g.expires_at > :now)
               AND g.purpose='PROFILE_PUBLICATION'
               AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
             ORDER BY g.granted_at DESC LIMIT 1"
        );
        $rights->execute(['asset' => $assetId, 'now' => gmdate('Y-m-d H:i:s', $now)]);
        $rightsRow = $rights->fetch(PDO::FETCH_ASSOC);
        if (!is_array($rightsRow) || !is_string($rightsRow['subject_user_id'])
            || !is_string($rightsRow['country_code'])
            || hash_equals($rightsRow['subject_user_id'], $reviewer->userId)
            || !$this->authorization->allows($reviewer->userId, 'profile.media.review', $resource, $reviewer->authLevel)) {
            return null;
        }
        $policyEvaluator = new JurisdictionPolicyService($this->pdo);
        $decisionAt = new \\DateTimeImmutable('@' . $now);
        if ($policyEvaluator->evaluate($rightsRow['country_code'], 'PROFILE_PUBLICATION', $decisionAt)['allowed'] !== true
            || $policyEvaluator->evaluate($rightsRow['country_code'], 'MEDIA_PUBLICATION', $decisionAt)['allowed'] !== true) {
            return null;
        }

        $existing = $this->pdo->prepare(
            "SELECT id FROM media_renditions
             WHERE asset_id=:asset AND rendition_type='PUBLIC' AND revoked_at IS NULL
             ORDER BY created_at DESC LIMIT 1"
        );
        $existing->execute(['asset' => $assetId]);
        $existingId = $existing->fetchColumn();
        if (is_string($existingId)) {
            return $existingId;
        }

        if (!function_exists('imagecreatefromjpeg') || !function_exists('imagejpeg')) {
            return null;
        }
        $source = rtrim($this->storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $asset['storage_key'];
        $realRoot = realpath($this->storageRoot);
        $realSource = realpath($source);
        if (!is_string($realRoot) || !is_string($realSource)
            || !str_starts_with($realSource, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            || !is_file($realSource)) {
            return null;
        }
        $sourceSize = filesize($realSource);
        $sourceHash = hash_file('sha256', $realSource);
        if (!is_int($sourceSize) || $sourceSize !== (int) $asset['byte_size']
            || !is_string($sourceHash) || !hash_equals((string) $asset['content_sha256'], $sourceHash)) {
            return null;
        }

        $image = @imagecreatefromjpeg($realSource);
        if (!$image instanceof \GdImage) {
            return null;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, 1800 / max(1, $width), 2400 / max(1, $height));
        $targetWidth = max(1, (int) floor($width * $scale));
        $targetHeight = max(1, (int) floor($height * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagecopyresampled($target, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($image);

        $id = self::uuid();
        $key = 'public-renditions/' . $id . '.jpg';
        $destination = rtrim($this->storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $key;
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            imagedestroy($target);
            return null;
        }
        $written = @imagejpeg($target, $destination, 86);
        imagedestroy($target);
        if (!$written || !is_file($destination)) {
            @unlink($destination);
            return null;
        }
        @chmod($destination, 0600);
        $size = filesize($destination);
        $digest = hash_file('sha256', $destination);
        if (!is_int($size) || $size < 1 || !is_string($digest)) {
            @unlink($destination);
            return null;
        }

        $insert = $this->pdo->prepare(
            "INSERT INTO media_renditions
                (id, asset_id, rendition_key, rendition_type, detected_mime, content_sha256, byte_size, width, height, created_at)
             VALUES (:id, :asset, :key, 'PUBLIC', 'image/jpeg', :hash, :bytes, :width, :height, :created)"
        );
        $insert->execute([
            'id' => $id,
            'asset' => $assetId,
            'key' => $key,
            'hash' => $digest,
            'bytes' => $size,
            'width' => $targetWidth,
            'height' => $targetHeight,
            'created' => gmdate('Y-m-d H:i:s', $now),
        ]);

        return $id;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
