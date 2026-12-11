<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class ProfileModerationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        private readonly ProfileLifecyclePolicy $lifecycle = new ProfileLifecyclePolicy(),
    ) {
    }

    /** @return list<array<string, string|null>> */
    public function queue(string $reviewerSessionToken, int $limit = 25, ?int $now = null): ?array
    {
        $now ??= time();
        $limit = max(1, min(50, $limit));
        $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
        if ($reviewer === null) {
            return [];
        }
        $global = $this->authorization->allows(
            $reviewer->userId,
            'profile.moderate',
            [],
            $reviewer->authLevel
        );
        if (!$global) {
            $scopes = $this->pdo->prepare(
                "SELECT COUNT(*) FROM user_roles ur
                 INNER JOIN roles r ON r.id=ur.role_id
                 WHERE ur.user_id=:user AND r.role_slug='profile_moderator'
                   AND ur.scope_type='case' AND ur.scope_id IS NOT NULL"
            );
            $scopes->execute(['user' => $reviewer->userId]);
            if ((int) $scopes->fetchColumn() < 1) {
                return null;
            }
        }
        $query = $this->pdo->prepare(
            "SELECT c.id, c.profile_id, c.revision_id, c.status, c.opened_at,
                    c.assigned_reviewer_id, p.slug, p.display_name, r.revision_number, r.snapshot_json
             FROM profile_moderation_cases c
             INNER JOIN companion_profiles p ON p.id=c.profile_id
             INNER JOIN companion_profile_revisions r ON r.id=c.revision_id
             WHERE c.status IN ('OPEN', 'IN_REVIEW')
               AND p.owner_user_id <> :reviewer_owner
             ORDER BY c.opened_at ASC LIMIT :limit"
        );
        $query->bindValue('reviewer_owner', $reviewer->userId);
        $query->bindValue('limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $items = [];
        foreach ($query->fetchAll() as $row) {
            if (!$global && !$this->authorization->allows(
                $reviewer->userId,
                'profile.moderate',
                ['case_id' => (string) $row['id']],
                $reviewer->authLevel
            )) {
                continue;
            }
            if (is_string($row['assigned_reviewer_id'])
                && !hash_equals($row['assigned_reviewer_id'], $reviewer->userId)) {
                continue;
            }
            $snapshot = is_string($row['snapshot_json'])
                ? json_decode($row['snapshot_json'], true)
                : null;
            if (!is_array($snapshot)) {
                continue;
            }
            $items[] = [
                'case_id' => (string) $row['id'],
                'profile_slug' => (string) $row['slug'],
                'display_name' => (string) ($snapshot['display_name'] ?? $row['display_name']),
                'headline' => is_string($snapshot['headline'] ?? null) ? (string) $snapshot['headline'] : '',
                'biography' => is_string($snapshot['biography'] ?? null) ? (string) $snapshot['biography'] : '',
                'region_label' => is_string($snapshot['region_label'] ?? null) ? (string) $snapshot['region_label'] : '',
                'country_code' => is_string($snapshot['country_code'] ?? null) ? (string) $snapshot['country_code'] : '',
                'revision_number' => (string) $row['revision_number'],
                'status' => (string) $row['status'],
                'opened_at' => (string) $row['opened_at'],
                'assigned' => $row['assigned_reviewer_id'] === null ? null : 'assigned',
            ];
        }

        return $items;
    }

    /** @return list<array{user_id:string,email:string}>|null */
    public function assignableReviewers(string $adminSessionToken, int $limit = 100, ?int $now = null): ?array
    {
        $now ??= time();
        $admin = $this->sessions->authenticate($adminSessionToken, $now);
        if ($admin === null || !$this->authorization->allows(
            $admin->userId,
            'profile.case.assign',
            [],
            $admin->authLevel
        )) {
            return null;
        }
        $limit = max(1, min(100, $limit));
        $query = $this->pdo->prepare(
            "SELECT u.id, u.email FROM users u
             WHERE u.status='ACTIVE' AND u.email_verified_at IS NOT NULL
               AND (EXISTS (SELECT 1 FROM mfa_methods m WHERE m.user_id=u.id AND m.status='ACTIVE')
                    OR EXISTS (SELECT 1 FROM webauthn_credentials w WHERE w.user_id=u.id AND w.revoked_at IS NULL))
               AND EXISTS (
                   SELECT 1 FROM user_roles ur
                   INNER JOIN roles r ON r.id=ur.role_id
                   WHERE ur.user_id=u.id AND ur.scope_type='global'
                     AND r.role_slug IN ('super_admin', 'security_administrator',
                         'verification_reviewer', 'safety_reviewer', 'content_editor', 'support_operator')
               )
             ORDER BY u.email_normalized ASC LIMIT :limit"
        );
        $query->bindValue('limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $reviewers = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $reviewers[] = ['user_id' => (string) $row['id'], 'email' => (string) $row['email']];
        }
        return $reviewers;
    }

    public function suspendOrArchive(
        string $adminSessionToken,
        string $profileId,
        string $action,
        string $reasonCode,
        ?int $now = null,
    ): bool {
        $target = ['SUSPEND' => 'SUSPENDED', 'ARCHIVE' => 'ARCHIVED'][$action] ?? null;
        if ($target === null || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            return false;
        }
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $admin = $this->sessions->authenticate($adminSessionToken, $now);
            if ($admin === null || !$this->authorization->allows(
                $admin->userId,
                'profile.publication.manage',
                [],
                $admin->authLevel
            )) {
                $this->pdo->rollBack();
                return false;
            }
            $query = $this->pdo->prepare(
                'SELECT lifecycle_state, current_revision_id FROM companion_profiles WHERE id=:id FOR UPDATE'
            );
            $query->execute(['id' => $profileId]);
            $profile = $query->fetch();
            if (!is_array($profile)
                || !$this->lifecycle->canTransition((string) $profile['lifecycle_state'], $target)
                || !is_string($profile['current_revision_id'])) {
                $this->pdo->rollBack();
                return false;
            }
            $revision = $this->pdo->prepare(
                'SELECT content_hash FROM companion_profile_revisions WHERE id=:id AND profile_id=:profile'
            );
            $revision->execute(['id' => $profile['current_revision_id'], 'profile' => $profileId]);
            $hash = $revision->fetchColumn();
            if (!is_string($hash)) {
                $this->pdo->rollBack();
                return false;
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                'UPDATE companion_profiles SET lifecycle_state=:state,
                    suspended_at=CASE WHEN :state_for_time=\'SUSPENDED\' THEN :suspended ELSE suspended_at END,
                    archived_at=CASE WHEN :state_for_archive=\'ARCHIVED\' THEN :archived ELSE archived_at END,
                    updated_at=:updated WHERE id=:id'
            );
            $update->execute([
                'state' => $target,
                'state_for_time' => $target,
                'suspended' => $timestamp,
                'state_for_archive' => $target,
                'archived' => $timestamp,
                'updated' => $timestamp,
                'id' => $profileId,
            ]);
            if ($profile['lifecycle_state'] === 'PUBLISHED') {
                $publication = $this->pdo->prepare(
                    "INSERT INTO companion_profile_publications
                        (profile_id, revision_id, revision_hash, actor_user_id, action, reason_code, created_at)
                     VALUES (:profile, :revision, :hash, :actor, 'UNPUBLISH', :reason, :created)"
                );
                $publication->execute([
                    'profile' => $profileId,
                    'revision' => $profile['current_revision_id'],
                    'hash' => $hash,
                    'actor' => $admin->userId,
                    'reason' => $reasonCode,
                    'created' => $timestamp,
                ]);
            }
            $case = $this->pdo->prepare(
                'SELECT id FROM profile_moderation_cases WHERE profile_id=:profile ORDER BY opened_at DESC LIMIT 1'
            );
            $case->execute(['profile' => $profileId]);
            $caseId = $case->fetchColumn();
            if (is_string($caseId)) {
                $event = $this->pdo->prepare(
                    'INSERT INTO profile_moderation_events
                        (case_id, actor_user_id, event_type, reason_code, created_at)
                     VALUES (:case, :actor, :type, :reason, :created)'
                );
                $event->execute([
                    'case' => $caseId,
                    'actor' => $admin->userId,
                    'type' => $target,
                    'reason' => $reasonCode,
                    'created' => $timestamp,
                ]);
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

    public function assignCase(string $adminSessionToken, string $caseId, string $reviewerUserId, ?int $now = null): bool
    {
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $admin = $this->sessions->authenticate($adminSessionToken, $now);
            if ($admin === null || !$this->authorization->allows(
                $admin->userId,
                'profile.case.assign',
                [],
                $admin->authLevel
            )) {
                $this->pdo->rollBack();
                return false;
            }

            $case = $this->pdo->prepare(
                'SELECT c.id, c.profile_id, c.status, c.assigned_reviewer_id, p.owner_user_id
                 FROM profile_moderation_cases c
                 INNER JOIN companion_profiles p ON p.id=c.profile_id
                 WHERE c.id=:id FOR UPDATE'
            );
            $case->execute(['id' => $caseId]);
            $caseRow = $case->fetch();
            if (!is_array($caseRow) || !in_array($caseRow['status'], ['OPEN', 'IN_REVIEW'], true)
                || hash_equals((string) $caseRow['owner_user_id'], $reviewerUserId)
                || hash_equals((string) $caseRow['owner_user_id'], $admin->userId)
                || hash_equals($admin->userId, $reviewerUserId)) {
                $this->pdo->rollBack();
                return false;
            }

            $reviewer = $this->pdo->prepare(
                "SELECT u.id FROM users u WHERE u.id=:id AND u.status='ACTIVE'
                 AND u.email_verified_at IS NOT NULL
                 AND (EXISTS (SELECT 1 FROM mfa_methods m WHERE m.user_id=u.id AND m.status='ACTIVE')
                    OR EXISTS (SELECT 1 FROM webauthn_credentials w WHERE w.user_id=u.id AND w.revoked_at IS NULL))
                 AND EXISTS (
                     SELECT 1 FROM user_roles ur
                     INNER JOIN roles r ON r.id=ur.role_id
                     WHERE ur.user_id=u.id AND ur.scope_type='global'
                       AND r.role_slug IN ('super_admin', 'security_administrator',
                           'verification_reviewer', 'safety_reviewer', 'content_editor', 'support_operator')
                 )"
            );
            $reviewer->execute(['id' => $reviewerUserId]);
            if (!is_string($reviewer->fetchColumn())) {
                $this->pdo->rollBack();
                return false;
            }

            $role = $this->pdo->prepare("SELECT id FROM roles WHERE role_slug='profile_moderator' AND is_active=1");
            $role->execute();
            $roleId = $role->fetchColumn();
            if (!is_string($roleId) && !is_int($roleId)) {
                $this->pdo->rollBack();
                return false;
            }

            if (is_string($caseRow['assigned_reviewer_id']) && $caseRow['assigned_reviewer_id'] !== $reviewerUserId) {
                $revokePrevious = $this->pdo->prepare(
                    "DELETE FROM user_roles WHERE user_id=:user AND role_id=:role AND scope_type='case' AND scope_id=:case"
                );
                $revokePrevious->execute([
                    'user' => $caseRow['assigned_reviewer_id'],
                    'role' => $roleId,
                    'case' => $caseId,
                ]);
            }

            $grant = $this->pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 VALUES (:user, :role, 'case', :case)
                 ON DUPLICATE KEY UPDATE scope_id=VALUES(scope_id)"
            );
            $grant->execute(['user' => $reviewerUserId, 'role' => $roleId, 'case' => $caseId]);

            $update = $this->pdo->prepare(
                "UPDATE profile_moderation_cases SET assigned_reviewer_id=:reviewer, status='IN_REVIEW'
                 WHERE id=:id"
            );
            $update->execute(['reviewer' => $reviewerUserId, 'id' => $caseId]);
            $profileState = $this->pdo->prepare(
                'SELECT lifecycle_state FROM companion_profiles WHERE id=:profile FOR UPDATE'
            );
            $profileState->execute(['profile' => $caseRow['profile_id']]);
            $currentProfileState = $profileState->fetchColumn();
            if (!in_array($currentProfileState, ['SUBMITTED', 'IN_REVIEW'], true)) {
                throw new RuntimeException('Profile is not in a reviewable lifecycle state.');
            }
            if ($currentProfileState === 'SUBMITTED') {
                $profileUpdate = $this->pdo->prepare(
                    "UPDATE companion_profiles SET lifecycle_state='IN_REVIEW' WHERE id=:profile"
                );
                $profileUpdate->execute(['profile' => $caseRow['profile_id']]);
            }

            $event = $this->pdo->prepare(
                "INSERT INTO profile_moderation_events
                    (case_id, actor_user_id, event_type, reason_code, created_at)
                 VALUES (:case, :actor, 'ASSIGNED', 'REVIEWER_ASSIGNED', :created)"
            );
            $event->execute([
                'case' => $caseId,
                'actor' => $admin->userId,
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

    public function decide(
        string $reviewerSessionToken,
        string $caseId,
        string $decision,
        string $reasonCode,
        ?string $privateNote = null,
        ?int $now = null,
    ): bool {
        $targets = [
            'APPROVE' => ['APPROVED', 'APPROVED'],
            'REJECT' => ['REJECTED', 'REJECTED'],
            'REQUEST_CHANGES' => ['CHANGES_REQUESTED', 'CHANGES_REQUESTED'],
        ];
        if (!isset($targets[$decision])
            || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1
            || ($privateNote !== null && mb_strlen($privateNote) > 2000)) {
            return false;
        }

        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
            if ($reviewer === null || !$this->authorization->allows(
                $reviewer->userId,
                'profile.moderate',
                ['case_id' => $caseId],
                $reviewer->authLevel
            )) {
                $this->pdo->rollBack();
                return false;
            }

            $query = $this->pdo->prepare(
                'SELECT c.profile_id, c.revision_id, c.status, c.assigned_reviewer_id,
                        p.owner_user_id, p.lifecycle_state, r.content_hash, r.snapshot_json
                 FROM profile_moderation_cases c
                 INNER JOIN companion_profiles p ON p.id=c.profile_id
                 INNER JOIN companion_profile_revisions r ON r.id=c.revision_id
                 WHERE c.id=:id FOR UPDATE'
            );
            $query->execute(['id' => $caseId]);
            $row = $query->fetch();
            if (!is_array($row)
                || !in_array($row['status'], ['OPEN', 'IN_REVIEW'], true)
                || !in_array($row['lifecycle_state'], ['SUBMITTED', 'IN_REVIEW'], true)
                || hash_equals((string) $row['owner_user_id'], $reviewer->userId)
                || !is_string($row['snapshot_json'])
                || !is_string($row['content_hash'])
                || !hash_equals((string) $row['content_hash'], hash('sha256', (string) $row['snapshot_json']))
                || ($row['assigned_reviewer_id'] !== null && $row['assigned_reviewer_id'] !== $reviewer->userId)
                || !$this->lifecycle->canTransition((string) $row['lifecycle_state'], $targets[$decision][0])) {
                $this->pdo->rollBack();
                return false;
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $updateCase = $this->pdo->prepare(
                'UPDATE profile_moderation_cases SET status=:status, closed_at=:closed WHERE id=:id'
            );
            $updateCase->execute([
                'status' => $decision === 'REQUEST_CHANGES' ? 'CHANGES_REQUESTED' : 'CLOSED',
                'closed' => $timestamp,
                'id' => $caseId,
            ]);
            $updateRevision = $this->pdo->prepare(
                'UPDATE companion_profile_revisions SET moderation_status=:status WHERE id=:id'
            );
            $updateRevision->execute(['status' => $targets[$decision][1], 'id' => $row['revision_id']]);
            $updateProfile = $this->pdo->prepare(
                'UPDATE companion_profiles SET lifecycle_state=:state, updated_at=:updated WHERE id=:id'
            );
            $updateProfile->execute([
                'state' => $targets[$decision][0],
                'updated' => $timestamp,
                'id' => $row['profile_id'],
            ]);
            $event = $this->pdo->prepare(
                'INSERT INTO profile_moderation_events
                    (case_id, actor_user_id, event_type, reason_code, note_private, created_at)
                 VALUES (:case, :actor, :event, :reason, :note, :created)'
            );
            $event->execute([
                'case' => $caseId,
                'actor' => $reviewer->userId,
                'event' => $decision,
                'reason' => $reasonCode,
                'note' => $privateNote,
                'created' => $timestamp,
            ]);
            if (is_string($row['assigned_reviewer_id'])) {
                $role = $this->pdo->prepare("SELECT id FROM roles WHERE role_slug='profile_moderator'");
                $role->execute();
                $roleId = $role->fetchColumn();
                if (is_string($roleId) || is_int($roleId)) {
                    $revoke = $this->pdo->prepare(
                        "DELETE FROM user_roles WHERE user_id=:user AND role_id=:role AND scope_type='case' AND scope_id=:case"
                    );
                    $revoke->execute([
                        'user' => $row['assigned_reviewer_id'],
                        'role' => $roleId,
                        'case' => $caseId,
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
