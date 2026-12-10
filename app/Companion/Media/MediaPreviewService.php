<?php

declare(strict_types=1);

namespace Talyvane\Companion\Media;

use PDO;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class MediaPreviewService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        private readonly string $storageRoot,
    ) {
    }

    /** @return array{body:string,mime:string}|null */
    public function readForReviewer(string $sessionToken, string $assetId, ?int $now = null): ?array
    {
        if (preg_match('/\A[a-f0-9-]{36}\z/iD', $assetId) !== 1) {
            return null;
        }
        $now ??= time();
        $reviewer = $this->sessions->authenticate($sessionToken, $now);
        if ($reviewer === null) {
            return null;
        }

        $query = $this->pdo->prepare(
            "SELECT a.storage_key, a.byte_size, a.detected_mime, c.id AS case_id
             FROM media_assets a
             INNER JOIN companion_profile_media pm ON pm.asset_id=a.id
             INNER JOIN companion_profiles p ON p.id=pm.profile_id AND p.current_revision_id=pm.revision_id
             INNER JOIN profile_moderation_cases c ON c.revision_id=pm.revision_id
             WHERE a.id=:asset AND a.retention_status='ACTIVE'
               AND c.status IN ('OPEN', 'IN_REVIEW')
             ORDER BY c.opened_at DESC LIMIT 1"
        );
        $query->execute(['asset' => $assetId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['detected_mime'] !== 'image/jpeg'
            || !$this->authorization->allows(
                $reviewer->userId,
                'profile.media.review',
                ['case_id' => (string) $row['case_id']],
                $reviewer->authLevel
            )) {
            return null;
        }

        $root = realpath($this->storageRoot);
        $path = realpath(rtrim($this->storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $row['storage_key']);
        if (!is_string($root) || !is_string($path)
            || !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            || !is_file($path)) {
            return null;
        }
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > MediaUploadPolicy::MAX_BYTES
            || $size !== (int) $row['byte_size']) {
            return null;
        }
        $body = file_get_contents($path);
        if (!is_string($body) || strlen($body) !== $size) {
            return null;
        }

        return ['body' => $body, 'mime' => 'image/jpeg'];
    }
}
