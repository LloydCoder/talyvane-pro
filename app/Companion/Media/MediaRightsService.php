<?php

declare(strict_types=1);

namespace Talyvane\Companion\Media;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class MediaRightsService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /** @param list<string> $channels */
    public function grant(
        string $sessionToken,
        string $assetId,
        string $subjectUserId,
        string $purpose,
        array $channels,
        ?string $privateEvidenceReference = null,
        ?int $now = null,
    ): string {
        $now ??= time();
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || $actor->userId !== $subjectUserId
            || !$this->authorization->allows($actor->userId, 'profile.manage', ['owner_id' => $subjectUserId], $actor->authLevel)
            || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $purpose) !== 1
            || $channels === [] || count($channels) > 8
            || array_diff($channels, ['PUBLIC_PROFILE', 'PROMOTIONAL', 'INTERNAL_REVIEW']) !== []
            || ($privateEvidenceReference !== null && preg_match('/\A[a-zA-Z0-9._:-]{1,190}\z/D', $privateEvidenceReference) !== 1)) {
            throw new RuntimeException('Media rights grant is invalid or not authorized.');
        }

        $asset = $this->pdo->prepare("SELECT uploader_user_id, retention_status FROM media_assets WHERE id=:id");
        $asset->execute(['id' => $assetId]);
        $assetRow = $asset->fetch(PDO::FETCH_ASSOC);
        if (!is_array($assetRow) || $assetRow['uploader_user_id'] !== $subjectUserId || $assetRow['retention_status'] !== 'ACTIVE') {
            throw new RuntimeException('Media asset ownership could not be verified.');
        }

        $id = self::uuid();
        $insert = $this->pdo->prepare(
            'INSERT INTO media_rights_grants
                (id, asset_id, subject_user_id, granted_by, purpose, channels_json, evidence_reference, granted_at)
             VALUES (:id, :asset, :subject, :actor, :purpose, :channels, :evidence, :granted)'
        );
        $channelsJson = json_encode(array_values(array_unique($channels)), JSON_THROW_ON_ERROR);
        $this->pdo->beginTransaction();
        try {
            $insert->execute([
                'id' => $id,
                'asset' => $assetId,
                'subject' => $subjectUserId,
                'actor' => $actor->userId,
                'purpose' => $purpose,
                'channels' => $channelsJson,
                'evidence' => $privateEvidenceReference,
                'granted' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $event = $this->pdo->prepare(
                "INSERT INTO media_rights_events
                    (grant_id, asset_id, actor_user_id, event_type, reason_code, channels_json, created_at)
                 VALUES (:grant, :asset, :actor, 'GRANTED', 'OWNER_CONSENT_RECORDED', :channels, :created)"
            );
            $event->execute([
                'grant' => $id,
                'asset' => $assetId,
                'actor' => $actor->userId,
                'channels' => $channelsJson,
                'created' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function revoke(
        string $sessionToken,
        string $grantId,
        string $reasonCode,
        ?int $now = null,
    ): bool {
        $now ??= time();
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT g.asset_id, g.subject_user_id, a.uploader_user_id
                 FROM media_rights_grants g INNER JOIN media_assets a ON a.id=g.asset_id
                 WHERE g.id=:id AND g.revoked_at IS NULL FOR UPDATE'
            );
            $query->execute(['id' => $grantId]);
            $row = $query->fetch();
            if (!is_array($row) || $actor->userId !== $row['subject_user_id']
                || $actor->userId !== $row['uploader_user_id']) {
                $this->pdo->rollBack();
                return false;
            }

            $update = $this->pdo->prepare(
                'UPDATE media_rights_grants SET revoked_at=:revoked, revoked_by=:actor, revocation_reason=:reason
                 WHERE id=:id AND revoked_at IS NULL'
            );
            $update->execute([
                'revoked' => gmdate('Y-m-d H:i:s', $now),
                'actor' => $actor->userId,
                'reason' => $reasonCode,
                'id' => $grantId,
            ]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return false;
            }
            $published = $this->pdo->prepare(
                "SELECT p.id AS profile_id, p.current_revision_id, r.content_hash
                 FROM companion_profile_media pm
                 INNER JOIN companion_profiles p ON p.id=pm.profile_id AND p.current_revision_id=pm.revision_id
                 INNER JOIN companion_profile_revisions r ON r.id=p.current_revision_id
                 WHERE pm.rights_grant_id=:grant AND p.lifecycle_state='PUBLISHED'
                 FOR UPDATE"
            );
            $published->execute(['grant' => $grantId]);
            foreach ($published->fetchAll(PDO::FETCH_ASSOC) as $profile) {
                $suspend = $this->pdo->prepare(
                    "UPDATE companion_profiles SET lifecycle_state='SUSPENDED',
                        suspended_at=:suspended, updated_at=:updated
                     WHERE id=:id AND lifecycle_state='PUBLISHED'"
                );
                $suspend->execute([
                    'suspended' => gmdate('Y-m-d H:i:s', $now),
                    'updated' => gmdate('Y-m-d H:i:s', $now),
                    'id' => $profile['profile_id'],
                ]);
                if ($suspend->rowCount() === 1) {
                    $publication = $this->pdo->prepare(
                        "INSERT INTO companion_profile_publications
                            (profile_id, revision_id, revision_hash, actor_user_id, action, reason_code, created_at)
                         VALUES (:profile, :revision, :hash, :actor, 'UNPUBLISH', 'MEDIA_RIGHTS_REVOKED', :created)"
                    );
                    $publication->execute([
                        'profile' => $profile['profile_id'],
                        'revision' => $profile['current_revision_id'],
                        'hash' => $profile['content_hash'],
                        'actor' => $actor->userId,
                        'created' => gmdate('Y-m-d H:i:s', $now),
                    ]);
                }
            }

            $event = $this->pdo->prepare(
                "INSERT INTO media_rights_events
                    (grant_id, asset_id, actor_user_id, event_type, reason_code, channels_json, created_at)
                 VALUES (:grant, :asset, :actor, 'REVOKED', :reason, NULL, :created)"
            );
            $event->execute([
                'grant' => $grantId,
                'asset' => $row['asset_id'],
                'actor' => $actor->userId,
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

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
