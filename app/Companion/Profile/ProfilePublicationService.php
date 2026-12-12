<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class ProfilePublicationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        private readonly ProfilePublicationPolicy $policy = new ProfilePublicationPolicy(),
    ) {
    }

    public function publish(string $adminSessionToken, string $profileId, ?int $now = null): bool
    {
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $actor = $this->sessions->authenticate($adminSessionToken, $now);
            if ($actor === null || !$this->authorization->allows(
                $actor->userId,
                'profile.publication.manage',
                [],
                $actor->authLevel
            )) {
                $this->pdo->rollBack();
                return false;
            }

            $query = $this->pdo->prepare(
                'SELECT p.id, p.owner_user_id, p.lifecycle_state, p.publication_consent_at,
                        p.publication_consent_revoked_at, p.jurisdiction_status, p.current_revision_id,
                        u.status AS account_status, u.email_verified_at,
                        r.content_hash, r.snapshot_json, r.moderation_status
                 FROM companion_profiles p
                 INNER JOIN users u ON u.id=p.owner_user_id
                 INNER JOIN companion_profile_revisions r ON r.id=p.current_revision_id
                 WHERE p.id=:id FOR UPDATE'
            );
            $query->execute(['id' => $profileId]);
            $profile = $query->fetch();
            if (!is_array($profile) || $profile['lifecycle_state'] !== 'APPROVED'
                || hash_equals((string) $profile['owner_user_id'], $actor->userId)) {
                $this->pdo->rollBack();
                return false;
            }
            $assignment = $this->pdo->prepare(
                'SELECT assigned_reviewer_id FROM profile_moderation_cases
                 WHERE revision_id=:revision ORDER BY opened_at DESC LIMIT 1 FOR UPDATE'
            );
            $assignment->execute(['revision' => $profile['current_revision_id']]);
            $assignedReviewer = $assignment->fetchColumn();
            if (is_string($assignedReviewer) && hash_equals($assignedReviewer, $actor->userId)) {
                $this->pdo->rollBack();
                return false;
            }

            $age = $this->currentVerification((string) $profile['owner_user_id'], 'AGE', $now);
            $identity = $this->currentVerification((string) $profile['owner_user_id'], 'IDENTITY', $now);
            $media = $this->pdo->prepare(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN a.scan_status='CLEAN' AND a.moderation_status='APPROVED'
                            AND pm.approved_at IS NOT NULL AND mr.subject_user_id=:owner
                            AND a.uploader_user_id=mr.subject_user_id AND mr.purpose='PROFILE_PUBLICATION'
                            AND a.retention_status='ACTIVE'
                            AND mr.revoked_at IS NULL AND (mr.expires_at IS NULL OR mr.expires_at > :now)
                            AND JSON_CONTAINS(mr.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
                            AND EXISTS (SELECT 1 FROM media_renditions rd WHERE rd.asset_id=a.id
                                AND rd.revoked_at IS NULL AND rd.rendition_type='PUBLIC')
                            THEN 1 ELSE 0 END) AS eligible
                 FROM companion_profile_media pm
                 INNER JOIN media_assets a ON a.id=pm.asset_id
                 INNER JOIN media_rights_grants mr ON mr.id=pm.rights_grant_id
                 WHERE pm.profile_id=:profile AND pm.revision_id=:revision"
            );
            $media->execute([
                'now' => gmdate('Y-m-d H:i:s', $now),
                'owner' => $profile['owner_user_id'],
                'profile' => $profileId,
                'revision' => $profile['current_revision_id'],
            ]);
            $mediaState = $media->fetch();
            $mediaValid = is_array($mediaState)
                && (int) $mediaState['total'] > 0
                && (int) $mediaState['total'] === (int) $mediaState['eligible'];

            $jurisdictionDecision = (new JurisdictionPolicyService($this->pdo))->evaluate(
                (string) $profile['country_code'],
                'PROFILE_PUBLICATION',
                new \DateTimeImmutable('@' . $now)
            );
            $facts = [
                'account_active' => $profile['account_status'] === 'ACTIVE' && $profile['email_verified_at'] !== null,
                'age_assured' => $age,
                'identity_proofed' => $identity,
                'publication_consent' => $profile['publication_consent_at'] !== null
                    && $profile['publication_consent_revoked_at'] === null,
                'moderation_approved' => $profile['moderation_status'] === 'APPROVED',
                'media_rights_valid' => $mediaValid,
                'jurisdiction_allowed' => $profile['jurisdiction_status'] === 'APPROVED' && $jurisdictionDecision['allowed'] === true,
                'revision_hash_matches' => is_string($profile['content_hash'])
                    && preg_match('/\\A[a-f0-9]{64}\\z/D', (string) $profile['content_hash']) === 1
                    && is_string($profile['snapshot_json'])
                    && hash_equals((string) $profile['content_hash'], hash('sha256', (string) $profile['snapshot_json'])),
            ];
            if (!$this->policy->allows($facts)) {
                $this->pdo->rollBack();
                return false;
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE companion_profiles SET lifecycle_state='PUBLISHED', published_at=:published, updated_at=:updated
                 WHERE id=:id AND lifecycle_state='APPROVED'"
            );
            $update->execute(['published' => $timestamp, 'updated' => $timestamp, 'id' => $profileId]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return false;
            }
            $publication = $this->pdo->prepare(
                "INSERT INTO companion_profile_publications
                    (profile_id, revision_id, revision_hash, actor_user_id, action, reason_code, created_at)
                 VALUES (:profile, :revision, :hash, :actor, 'PUBLISH', 'ELIGIBILITY_GATES_PASSED', :created)"
            );
            $publication->execute([
                'profile' => $profileId,
                'revision' => $profile['current_revision_id'],
                'hash' => $profile['content_hash'],
                'actor' => $actor->userId,
                'created' => $timestamp,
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

    private function currentVerification(string $userId, string $type, int $now): bool
    {
        $query = $this->pdo->prepare(
            'SELECT status, expires_at FROM verification_cases
             WHERE user_id=:user AND verification_type=:type
             ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        $query->execute(['user' => $userId, 'type' => $type]);
        $row = $query->fetch();

        return is_array($row)
            && $row['status'] === 'PASSED'
            && is_string($row['expires_at'])
            && strtotime($row['expires_at'] . ' UTC') > $now;
    }
}
