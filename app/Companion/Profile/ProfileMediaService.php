<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use RuntimeException;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class ProfileMediaService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function attach(
        string $sessionToken,
        string $profileId,
        string $assetId,
        string $rightsGrantId,
        string $altText,
        int $sortOrder = 0,
        bool $cover = false,
        ?int $now = null,
    ): string {
        $now ??= time();
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || !$this->authorization->allows(
            $actor->userId,
            'profile.manage',
            ['owner_id' => $actor->userId],
            $actor->authLevel
        ) || trim($altText) === '' || mb_strlen($altText) > 180 || $sortOrder < 0 || $sortOrder > 100) {
            throw new RuntimeException('Profile media association is invalid or unauthorized.');
        }

        $profile = $this->pdo->prepare(
            "SELECT current_revision_id, lifecycle_state FROM companion_profiles
             WHERE id=:profile AND owner_user_id=:owner LIMIT 1"
        );
        $profile->execute(['profile' => $profileId, 'owner' => $actor->userId]);
        $profileRow = $profile->fetch();
        if (!is_array($profileRow) || !is_string($profileRow['current_revision_id'])
            || !in_array($profileRow['lifecycle_state'], ['SUBMITTED', 'IN_REVIEW', 'CHANGES_REQUESTED'], true)) {
            throw new RuntimeException('Media can only be attached to an active submitted revision.');
        }

        $grant = $this->pdo->prepare(
            "SELECT g.id FROM media_rights_grants g
             INNER JOIN media_assets a ON a.id=g.asset_id
             WHERE g.id=:grant AND g.asset_id=:asset AND g.subject_user_id=:subject_owner
               AND a.uploader_user_id=:uploader_owner AND g.purpose='PROFILE_PUBLICATION' AND g.revoked_at IS NULL
               AND (g.expires_at IS NULL OR g.expires_at > :now)
               AND JSON_CONTAINS(g.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))"
        );
        $grant->execute([
            'grant' => $rightsGrantId,
            'asset' => $assetId,
            'subject_owner' => $actor->userId,
            'uploader_owner' => $actor->userId,
            'now' => gmdate('Y-m-d H:i:s', $now),
        ]);
        if (!is_string($grant->fetchColumn())) {
            throw new RuntimeException('A current explicit public-profile media rights grant is required.');
        }

        $id = self::uuid();
        $insert = $this->pdo->prepare(
            'INSERT INTO companion_profile_media
                (id, profile_id, revision_id, asset_id, rights_grant_id, sort_order, alt_text, is_cover, created_at)
             VALUES (:id, :profile, :revision, :asset, :grant, :sort, :alt, :cover, :created)'
        );
        $insert->execute([
            'id' => $id,
            'profile' => $profileId,
            'revision' => $profileRow['current_revision_id'],
            'asset' => $assetId,
            'grant' => $rightsGrantId,
            'sort' => $sortOrder,
            'alt' => trim($altText),
            'cover' => $cover ? 1 : 0,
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
