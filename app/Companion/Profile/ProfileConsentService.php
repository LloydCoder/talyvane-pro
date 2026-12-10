<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class ProfileConsentService
{
    public const CURRENT_CONSENT_VERSION = '2026-12-10';
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function grant(string $sessionToken, string $profileId, string $consentVersion, ?int $now = null): bool
    {
        if (preg_match('/\A[A-Za-z0-9._-]{1,40}\z/D', $consentVersion) !== 1) {
            return false;
        }
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $actor = $this->sessions->authenticate($sessionToken, $now);
            if ($actor === null || !$this->authorization->allows(
                $actor->userId,
                'profile.manage',
                ['owner_id' => $actor->userId],
                $actor->authLevel
            )) {
                $this->pdo->rollBack();
                return false;
            }
            $profile = $this->pdo->prepare(
                'SELECT lifecycle_state FROM companion_profiles WHERE id=:id AND owner_user_id=:owner FOR UPDATE'
            );
            $profile->execute(['id' => $profileId, 'owner' => $actor->userId]);
            $state = $profile->fetchColumn();
            if (!is_string($state) || in_array($state, ['WITHDRAWN', 'ARCHIVED', 'REJECTED'], true)) {
                $this->pdo->rollBack();
                return false;
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                'UPDATE companion_profiles SET publication_consent_at=:granted,
                    publication_consent_revoked_at=NULL, updated_at=:updated WHERE id=:id'
            );
            $update->execute(['granted' => $timestamp, 'updated' => $timestamp, 'id' => $profileId]);
            $event = $this->pdo->prepare(
                "INSERT INTO profile_consent_events
                    (profile_id, actor_user_id, consent_version, action, created_at)
                 VALUES (:profile, :actor, :version, 'GRANTED', :created)"
            );
            $event->execute([
                'profile' => $profileId,
                'actor' => $actor->userId,
                'version' => $consentVersion,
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

    public function revoke(string $sessionToken, string $profileId, string $consentVersion, ?int $now = null): bool
    {
        if (preg_match('/\A[A-Za-z0-9._-]{1,40}\z/D', $consentVersion) !== 1) {
            return false;
        }
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $actor = $this->sessions->authenticate($sessionToken, $now);
            if ($actor === null || !$this->authorization->allows(
                $actor->userId,
                'profile.manage',
                ['owner_id' => $actor->userId],
                $actor->authLevel
            )) {
                $this->pdo->rollBack();
                return false;
            }
            $profile = $this->pdo->prepare(
                'SELECT lifecycle_state, current_revision_id, publication_consent_at, publication_consent_revoked_at FROM companion_profiles
                 WHERE id=:id AND owner_user_id=:owner FOR UPDATE'
            );
            $profile->execute(['id' => $profileId, 'owner' => $actor->userId]);
            $row = $profile->fetch();
            if (!is_array($row) || $row['publication_consent_at'] === null || $row['publication_consent_revoked_at'] !== null) {
                $this->pdo->rollBack();
                return false;
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                'UPDATE companion_profiles SET publication_consent_revoked_at=:revoked,
                    suspended_at=CASE WHEN lifecycle_state=\'PUBLISHED\' THEN :suspended ELSE suspended_at END,
                    lifecycle_state=CASE WHEN lifecycle_state=\'PUBLISHED\' THEN \'SUSPENDED\' ELSE lifecycle_state END,
                    updated_at=:updated WHERE id=:id'
            );
            $update->execute([
                'revoked' => $timestamp,
                'suspended' => $timestamp,
                'updated' => $timestamp,
                'id' => $profileId,
            ]);
            $event = $this->pdo->prepare(
                "INSERT INTO profile_consent_events
                    (profile_id, actor_user_id, consent_version, action, created_at)
                 VALUES (:profile, :actor, :version, 'REVOKED', :created)"
            );
            $event->execute([
                'profile' => $profileId,
                'actor' => $actor->userId,
                'version' => $consentVersion,
                'created' => $timestamp,
            ]);

            if ($row['lifecycle_state'] === 'PUBLISHED' && is_string($row['current_revision_id'])) {
                $hash = $this->pdo->prepare('SELECT content_hash FROM companion_profile_revisions WHERE id=:id');
                $hash->execute(['id' => $row['current_revision_id']]);
                $revisionHash = $hash->fetchColumn();
                if (is_string($revisionHash)) {
                    $publication = $this->pdo->prepare(
                        "INSERT INTO companion_profile_publications
                            (profile_id, revision_id, revision_hash, actor_user_id, action, reason_code, created_at)
                         VALUES (:profile, :revision, :hash, :actor, 'UNPUBLISH', 'PUBLICATION_CONSENT_REVOKED', :created)"
                    );
                    $publication->execute([
                        'profile' => $profileId,
                        'revision' => $row['current_revision_id'],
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
