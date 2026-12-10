<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class CompanionProfileService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        private readonly ProfileLifecyclePolicy $lifecycle = new ProfileLifecyclePolicy(),
        private readonly ProfileContentPolicy $contentPolicy = new ProfileContentPolicy(),
    ) {
    }

    /** @param array<string, mixed> $input */
    public function createDraft(string $sessionToken, array $input, ?int $now = null): string
    {
        $now ??= time();
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || !$this->authorization->allows(
            $actor->userId,
            'profile.manage',
            ['owner_id' => $actor->userId],
            $actor->authLevel
        )) {
            throw new RuntimeException('Profile access denied.');
        }

        $fields = $this->validatedFields($input);
        $id = self::uuid();
        $slug = $this->slug($fields['display_name']) . '-' . bin2hex(random_bytes(4));
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $statement = $this->pdo->prepare(
            "INSERT INTO companion_profiles
                (id, owner_user_id, slug, lifecycle_state, display_name, headline, biography,
                 region_label, country_code, created_at, updated_at)
             VALUES (:id, :owner, :slug, 'DRAFT', :display_name, :headline, :biography,
                     :region, :country, :created, :updated)"
        );
        $statement->execute([
            'id' => $id,
            'owner' => $actor->userId,
            'slug' => $slug,
            'display_name' => $fields['display_name'],
            'headline' => $fields['headline'],
            'biography' => $fields['biography'],
            'region' => $fields['region_label'],
            'country' => $fields['country_code'],
            'created' => $timestamp,
            'updated' => $timestamp,
        ]);

        return $id;
    }

    /** @param array<string, mixed> $input */
    public function saveDraft(string $sessionToken, string $profileId, array $input, ?int $now = null): bool
    {
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $actor = $this->sessions->authenticate($sessionToken, $now);
            if ($actor === null) {
                $this->pdo->rollBack();
                return false;
            }
            $profile = $this->lockOwnedProfile($profileId, $actor->userId);
            if ($profile === null || !$this->authorization->allows(
                $actor->userId,
                'profile.manage',
                ['owner_id' => (string) $profile['owner_user_id']],
                $actor->authLevel
            ) || !in_array($profile['lifecycle_state'], ['DRAFT', 'CHANGES_REQUESTED'], true)) {
                $this->pdo->rollBack();
                return false;
            }

            $fields = $this->validatedFields($input);
            $update = $this->pdo->prepare(
                "UPDATE companion_profiles SET display_name=:display_name, headline=:headline,
                 biography=:biography, region_label=:region, country_code=:country, updated_at=:updated
                 WHERE id=:id AND owner_user_id=:owner AND lifecycle_state IN ('DRAFT', 'CHANGES_REQUESTED')"
            );
            $update->execute([
                'display_name' => $fields['display_name'],
                'headline' => $fields['headline'],
                'biography' => $fields['biography'],
                'region' => $fields['region_label'],
                'country' => $fields['country_code'],
                'updated' => gmdate('Y-m-d H:i:s', $now),
                'id' => $profileId,
                'owner' => $actor->userId,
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

    public function submit(string $sessionToken, string $profileId, ?int $now = null): ?string
    {
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $actor = $this->sessions->authenticate($sessionToken, $now);
            if ($actor === null) {
                $this->pdo->rollBack();
                return null;
            }
            $profile = $this->lockOwnedProfile($profileId, $actor->userId);
            if ($profile === null || !$this->authorization->allows(
                $actor->userId,
                'profile.manage',
                ['owner_id' => (string) $profile['owner_user_id']],
                $actor->authLevel
            ) || !$this->lifecycle->canTransition((string) $profile['lifecycle_state'], 'SUBMITTED')) {
                $this->pdo->rollBack();
                return null;
            }

            $revisionNumber = $this->pdo->prepare(
                'SELECT COALESCE(MAX(revision_number), 0) + 1 FROM companion_profile_revisions WHERE profile_id=:profile'
            );
            $revisionNumber->execute(['profile' => $profileId]);
            $number = (int) $revisionNumber->fetchColumn();
            $snapshot = [
                'display_name' => (string) $profile['display_name'],
                'headline' => (string) $profile['headline'],
                'biography' => (string) $profile['biography'],
                'region_label' => (string) $profile['region_label'],
                'country_code' => (string) $profile['country_code'],
            ];
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $hash = hash('sha256', $json);
            $revisionId = self::uuid();
            $timestamp = gmdate('Y-m-d H:i:s', $now);

            $insertRevision = $this->pdo->prepare(
                "INSERT INTO companion_profile_revisions
                    (id, profile_id, revision_number, snapshot_json, content_hash, submitted_by, submitted_at, moderation_status)
                 VALUES (:id, :profile, :number, :snapshot, :hash, :actor, :submitted, 'PENDING')"
            );
            $insertRevision->execute([
                'id' => $revisionId,
                'profile' => $profileId,
                'number' => $number,
                'snapshot' => $json,
                'hash' => $hash,
                'actor' => $actor->userId,
                'submitted' => $timestamp,
            ]);

            $caseId = self::uuid();
            $case = $this->pdo->prepare(
                "INSERT INTO profile_moderation_cases (id, profile_id, revision_id, status, opened_at)
                 VALUES (:id, :profile, :revision, 'OPEN', :opened)"
            );
            $case->execute(['id' => $caseId, 'profile' => $profileId, 'revision' => $revisionId, 'opened' => $timestamp]);

            $event = $this->pdo->prepare(
                "INSERT INTO profile_moderation_events
                    (case_id, actor_user_id, event_type, reason_code, created_at)
                 VALUES (:case, :actor, 'SUBMITTED', 'OWNER_SUBMISSION', :created)"
            );
            $event->execute(['case' => $caseId, 'actor' => $actor->userId, 'created' => $timestamp]);

            $update = $this->pdo->prepare(
                "UPDATE companion_profiles SET lifecycle_state='SUBMITTED', current_revision_id=:revision,
                    submitted_at=:submitted, updated_at=:updated WHERE id=:id AND owner_user_id=:owner"
            );
            $update->execute([
                'revision' => $revisionId,
                'submitted' => $timestamp,
                'updated' => $timestamp,
                'id' => $profileId,
                'owner' => $actor->userId,
            ]);
            $this->pdo->commit();

            return $revisionId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function withdraw(string $sessionToken, string $profileId, ?int $now = null): bool
    {
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $actor = $this->sessions->authenticate($sessionToken, $now);
            if ($actor === null) {
                $this->pdo->rollBack();
                return false;
            }
            $profile = $this->lockOwnedProfile($profileId, $actor->userId);
            if ($profile === null || !$this->authorization->allows(
                $actor->userId,
                'profile.manage',
                ['owner_id' => (string) $profile['owner_user_id']],
                $actor->authLevel
            ) || !$this->lifecycle->canTransition((string) $profile['lifecycle_state'], 'WITHDRAWN')) {
                $this->pdo->rollBack();
                return false;
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE companion_profiles SET lifecycle_state='WITHDRAWN', updated_at=:updated
                 WHERE id=:id AND owner_user_id=:owner"
            );
            $update->execute(['updated' => $timestamp, 'id' => $profileId, 'owner' => $actor->userId]);
            if (is_string($profile['current_revision_id'])) {
                $hashQuery = $this->pdo->prepare('SELECT content_hash FROM companion_profile_revisions WHERE id=:id');
                $hashQuery->execute(['id' => $profile['current_revision_id']]);
                $hash = $hashQuery->fetchColumn();
                if (is_string($hash)) {
                    $publication = $this->pdo->prepare(
                        "INSERT INTO companion_profile_publications
                            (profile_id, revision_id, revision_hash, actor_user_id, action, reason_code, created_at)
                         VALUES (:profile, :revision, :hash, :actor, 'UNPUBLISH', 'OWNER_WITHDRAWAL', :created)"
                    );
                    $publication->execute([
                        'profile' => $profileId,
                        'revision' => $profile['current_revision_id'],
                        'hash' => $hash,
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

    /** @return array<string, mixed>|null */
    public function currentOwnedProfile(string $sessionToken, ?int $now = null): ?array
    {
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null) {
            return null;
        }
        $query = $this->pdo->prepare(
            'SELECT * FROM companion_profiles WHERE owner_user_id=:owner LIMIT 1'
        );
        $query->execute(['owner' => $actor->userId]);
        $profile = $query->fetch();
        if (!is_array($profile) || !$this->authorization->allows(
            $actor->userId,
            'profile.manage',
            ['owner_id' => (string) $profile['owner_user_id']],
            $actor->authLevel
        )) {
            return null;
        }

        return $profile;
    }

    /** @return array<string, mixed>|null */
    public function ownedProfile(string $sessionToken, string $profileId, ?int $now = null): ?array
    {
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null) {
            return null;
        }
        $query = $this->pdo->prepare('SELECT * FROM companion_profiles WHERE id=:id AND owner_user_id=:owner LIMIT 1');
        $query->execute(['id' => $profileId, 'owner' => $actor->userId]);
        $profile = $query->fetch();
        if (!is_array($profile) || !$this->authorization->allows(
            $actor->userId,
            'profile.manage',
            ['owner_id' => (string) $profile['owner_user_id']],
            $actor->authLevel
        )) {
            return null;
        }

        return $profile;
    }

    /** @return array<string, mixed>|null */
    private function lockOwnedProfile(string $profileId, string $ownerId): ?array
    {
        $query = $this->pdo->prepare(
            'SELECT * FROM companion_profiles WHERE id=:id AND owner_user_id=:owner FOR UPDATE'
        );
        $query->execute(['id' => $profileId, 'owner' => $ownerId]);
        $profile = $query->fetch();

        return is_array($profile) ? $profile : null;
    }

    /** @param array<string, mixed> $input
     *  @return array{display_name:string,headline:string,biography:string,region_label:string,country_code:string}
     */
    private function validatedFields(array $input): array
    {
        $displayName = trim(is_string($input['display_name'] ?? null) ? $input['display_name'] : '');
        $headline = trim(is_string($input['headline'] ?? null) ? $input['headline'] : '');
        $biography = trim(is_string($input['biography'] ?? null) ? $input['biography'] : '');
        $region = trim(is_string($input['region_label'] ?? null) ? $input['region_label'] : '');
        $country = strtoupper(trim(is_string($input['country_code'] ?? null) ? $input['country_code'] : ''));

        if ($displayName === '' || mb_strlen($displayName) > 100
            || mb_strlen($headline) > 180 || mb_strlen($biography) > 4000
            || mb_strlen($region) > 100 || preg_match('/\A[A-Z]{2}\z/D', $country) !== 1) {
            throw new RuntimeException('Profile fields do not satisfy the publication content limits.');
        }

        if (!$this->contentPolicy->allows([
            'display_name' => $displayName,
            'headline' => $headline,
            'biography' => $biography,
            'region_label' => $region,
        ])) {
            throw new RuntimeException('Public profile content must not contain direct contact details or precise addresses.');
        }

        return [
            'display_name' => $displayName,
            'headline' => $headline,
            'biography' => $biography,
            'region_label' => $region,
            'country_code' => $country,
        ];
    }

    private function slug(string $value): string
    {
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $value) ?? '', '-'));
        return substr($slug === '' ? 'companion' : $slug, 0, 80);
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
