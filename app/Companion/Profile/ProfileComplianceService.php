<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class ProfileComplianceService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function decideJurisdiction(
        string $adminSessionToken,
        string $profileId,
        string $decision,
        string $reasonCode,
        ?int $now = null,
    ): bool {
        if (!in_array($decision, ['APPROVED', 'REJECTED'], true)
            || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            return false;
        }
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
                'SELECT jurisdiction_status, lifecycle_state, current_revision_id, owner_user_id
                 FROM companion_profiles WHERE id=:id FOR UPDATE'
            );
            $query->execute(['id' => $profileId]);
            $profile = $query->fetch();
            if (!is_array($profile) || $profile['jurisdiction_status'] === 'REJECTED'
                || hash_equals((string) $profile['owner_user_id'], $actor->userId)) {
                $this->pdo->rollBack();
                return false;
            }
            if (is_string($profile['current_revision_id'])) {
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
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                'UPDATE companion_profiles SET jurisdiction_status=:status,
                    suspended_at=CASE WHEN :decision2=\'REJECTED\' AND lifecycle_state=\'PUBLISHED\' THEN :suspended ELSE suspended_at END,
                    lifecycle_state=CASE WHEN :decision=\'REJECTED\' AND lifecycle_state=\'PUBLISHED\' THEN \'SUSPENDED\' ELSE lifecycle_state END,
                    updated_at=:updated WHERE id=:id'
            );
            $update->execute([
                'status' => $decision,
                'decision' => $decision,
                'decision2' => $decision,
                'suspended' => $timestamp,
                'updated' => $timestamp,
                'id' => $profileId,
            ]);
            $event = $this->pdo->prepare(
                'INSERT INTO profile_compliance_events
                    (profile_id, actor_user_id, previous_status, new_status, reason_code, created_at)
                 VALUES (:profile, :actor, :previous, :new, :reason, :created)'
            );
            $event->execute([
                'profile' => $profileId,
                'actor' => $actor->userId,
                'previous' => $profile['jurisdiction_status'],
                'new' => $decision,
                'reason' => $reasonCode,
                'created' => $timestamp,
            ]);

            if ($decision === 'REJECTED' && is_string($profile['current_revision_id'])) {
                $hash = $this->pdo->prepare('SELECT content_hash FROM companion_profile_revisions WHERE id=:id');
                $hash->execute(['id' => $profile['current_revision_id']]);
                $revisionHash = $hash->fetchColumn();
                if (is_string($revisionHash)) {
                    $publication = $this->pdo->prepare(
                        "INSERT INTO companion_profile_publications
                            (profile_id, revision_id, revision_hash, actor_user_id, action, reason_code, created_at)
                         VALUES (:profile, :revision, :hash, :actor, 'UNPUBLISH', 'JURISDICTION_REJECTED', :created)"
                    );
                    $publication->execute([
                        'profile' => $profileId,
                        'revision' => $profile['current_revision_id'],
                        'hash' => $revisionHash,
                        'actor' => $actor->userId,
                        'created' => $timestamp,
                    ]);
                }
            }
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
