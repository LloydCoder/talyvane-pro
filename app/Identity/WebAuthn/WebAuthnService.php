<?php

declare(strict_types=1);

namespace Talyvane\Identity\WebAuthn;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Counter\CounterChecker;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Talyvane\Identity\MfaAttemptThrottle;
use Talyvane\Identity\Security\TokenDigest;
use Talyvane\Identity\SecurityEventRecorder;
use Talyvane\Identity\Session\SessionGrant;
use Talyvane\Identity\Session\SessionService;
use Symfony\Component\Serializer\SerializerInterface;

final class WebAuthnService
{
    private SerializerInterface $serializer;
    private AuthenticatorAttestationResponseValidator $attestationValidator;
    private AuthenticatorAssertionResponseValidator $assertionValidator;

    public function __construct(
        private readonly PDO $pdo,
        private readonly WebAuthnConfiguration $configuration,
        private readonly SessionService $sessions,
        private readonly MfaAttemptThrottle $mfaThrottle,
        private readonly ?SecurityEventRecorder $events = null,
    ) {
        if (!$configuration->enabled) {
            throw new RuntimeException('WebAuthn is disabled.');
        }

        $support = new AttestationStatementSupportManager();
        $this->serializer = (new WebauthnSerializerFactory($support))->create();

        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([$configuration->origin], false);
        $factory->setCounterChecker(new ObservedCounterChecker());
        $this->attestationValidator = AuthenticatorAttestationResponseValidator::create($factory->creationCeremony());
        $this->assertionValidator = AuthenticatorAssertionResponseValidator::create($factory->requestCeremony());
    }

    /** @return array<string, mixed> */
    public function beginRegistration(string $userId, string $sessionId, ?int $now = null): array
    {
        $now ??= time();
        if ($userId === '' || $sessionId === '') {
            throw new RuntimeException('An authenticated session is required for passkey registration.');
        }

        $userQuery = $this->pdo->prepare(
            "SELECT email FROM users WHERE id = :user_id AND status = 'ACTIVE' AND email_verified_at IS NOT NULL"
        );
        $userQuery->execute(['user_id' => $userId]);
        $email = $userQuery->fetchColumn();
        if (!is_string($email) || $email === '') {
            throw new RuntimeException('An active verified account is required for passkey registration.');
        }

        $sessionQuery = $this->pdo->prepare(
            'SELECT id FROM auth_sessions WHERE id = :session_id AND user_id = :user_id
             AND auth_level >= 2 AND revoked_at IS NULL AND expires_at > :now AND created_at >= :recent'
        );
        $sessionQuery->execute([
            'session_id' => $sessionId,
            'user_id' => $userId,
            'now' => gmdate('Y-m-d H:i:s', $now),
            'recent' => gmdate('Y-m-d H:i:s', $now - 300),
        ]);
        if (!is_string($sessionQuery->fetchColumn())) {
            throw new RuntimeException('Recent MFA authentication is required to register a passkey.');
        }

        $existing = $this->activeCredentialRecords($userId);
        if (count($existing) >= 5) {
            throw new RuntimeException('The account has reached its active passkey limit.');
        }

        $challenge = random_bytes(32);
        $descriptors = array_map(
            static fn (CredentialRecord $record): PublicKeyCredentialDescriptor => $record->getPublicKeyCredentialDescriptor(),
            $existing
        );
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create('Maison Privé', $this->configuration->rpId),
            PublicKeyCredentialUserEntity::create($email, $userId, $email),
            $challenge,
            [
                PublicKeyCredentialParameters::createPk(-7),
                PublicKeyCredentialParameters::createPk(-257),
            ],
            AuthenticatorSelectionCriteria::create(
                null,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $descriptors,
            60000
        );

        return $this->storeChallenge($userId, $sessionId, null, 'REGISTRATION', $challenge, $options, $now);
    }

    public function completeRegistration(
        string $userId,
        string $sessionId,
        string $credentialJson,
        ?int $now = null
    ): bool {
        $now ??= time();
        if ($userId === '' || $sessionId === '' || strlen($credentialJson) > 32768) {
            return false;
        }

        try {
            $credential = $this->serializer->deserialize($credentialJson, PublicKeyCredential::class, 'json');
        } catch (Throwable) {
            return false;
        }
        if (!$credential instanceof PublicKeyCredential
            || !$credential->response instanceof AuthenticatorAttestationResponse
            || $credential->type !== PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY
            || $credential->rawId === '' || strlen($credential->rawId) > 1024) {
            return false;
        }

        $challenge = $credential->response->clientDataJSON->challenge;
        $this->pdo->beginTransaction();
        try {
            $sessionQuery = $this->pdo->prepare(
                "SELECT s.id FROM auth_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 WHERE s.id = :session_id AND s.user_id = :user_id AND s.auth_level >= 2
                   AND s.revoked_at IS NULL AND s.expires_at > :now AND s.created_at >= :recent
                   AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
                 FOR UPDATE"
            );
            $sessionQuery->execute([
                'session_id' => $sessionId,
                'user_id' => $userId,
                'now' => gmdate('Y-m-d H:i:s', $now),
                'recent' => gmdate('Y-m-d H:i:s', $now - 300),
            ]);
            if (!is_string($sessionQuery->fetchColumn())) {
                $this->pdo->rollBack();
                return false;
            }

            // Serialize credential-count decisions per account so parallel registrations cannot exceed the cap.
            $userLock = $this->pdo->prepare(
                "SELECT id FROM users
                 WHERE id = :user_id AND status = 'ACTIVE' AND email_verified_at IS NOT NULL
                 FOR UPDATE"
            );
            $userLock->execute(['user_id' => $userId]);
            if (!is_string($userLock->fetchColumn())) {
                $this->pdo->rollBack();
                return false;
            }

            $query = $this->pdo->prepare(
                "SELECT id, options_json FROM webauthn_challenges
                 WHERE challenge_hash = :challenge_hash AND user_id = :user_id
                   AND session_id = :session_id AND purpose = 'REGISTRATION'
                   AND consumed_at IS NULL AND expires_at > :now
                 FOR UPDATE"
            );
            $query->execute([
                'challenge_hash' => hash('sha256', $challenge),
                'user_id' => $userId,
                'session_id' => $sessionId,
                'now' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $this->pdo->rollBack();
                return false;
            }

            $options = $this->serializer->deserialize(
                (string) $row['options_json'],
                PublicKeyCredentialCreationOptions::class,
                'json'
            );
            if (!$options instanceof PublicKeyCredentialCreationOptions) {
                throw new RuntimeException('Stored passkey registration options are invalid.');
            }
            if ($credential->response->clientDataJSON->crossOrigin
                || $credential->response->clientDataJSON->topOrigin !== null) {
                throw new RuntimeException('Cross-origin passkey registration ceremonies are not supported.');
            }

            $record = $this->attestationValidator->check(
                $credential->response,
                $options,
                $this->configuration->rpId
            );
            if (!hash_equals($credential->rawId, $record->publicKeyCredentialId)
                || !hash_equals($userId, $record->userHandle)) {
                throw new RuntimeException('The passkey response is not bound to the expected account.');
            }

            $credentialHash = hash('sha256', $record->publicKeyCredentialId);
            $recordJson = $this->serializer->serialize($record, 'json');
            $createdAt = gmdate('Y-m-d H:i:s', $now);
            $duplicate = $this->pdo->prepare(
                'SELECT id, user_id, revoked_at FROM webauthn_credentials
                 WHERE credential_id_hash = :credential_hash LIMIT 1 FOR UPDATE'
            );
            $duplicate->execute(['credential_hash' => $credentialHash]);
            $existing = $duplicate->fetch(PDO::FETCH_ASSOC);
            $activeCredentials = $this->pdo->prepare(
                'SELECT id FROM webauthn_credentials
                 WHERE user_id = :user_id AND revoked_at IS NULL
                 FOR UPDATE'
            );
            $activeCredentials->execute(['user_id' => $userId]);
            $activeCredentialRows = $activeCredentials->fetchAll(PDO::FETCH_COLUMN);
            $addsActiveCredential = !is_array($existing) || $existing['revoked_at'] !== null;
            if ($addsActiveCredential && count($activeCredentialRows) >= 5) {
                throw new RuntimeException('The account has reached its active passkey limit.');
            }
            if (is_array($existing)) {
                if (!hash_equals((string) $existing['user_id'], $userId) || $existing['revoked_at'] === null) {
                    throw new RuntimeException('This passkey is already registered to an account.');
                }
                $reactivate = $this->pdo->prepare(
                    'UPDATE webauthn_credentials
                     SET credential_record_json = :record, sign_count = :counter,
                         backup_eligible = :backup_eligible, backup_status = :backup_status,
                         uv_initialized = :uv_initialized, counter_anomaly_at = NULL,
                         display_name = NULL, created_at = :created_at, last_used_at = NULL, revoked_at = NULL
                     WHERE id = :id AND user_id = :user_id AND revoked_at IS NOT NULL'
                );
                $reactivate->execute([
                    'record' => $recordJson,
                    'counter' => $record->counter,
                    'backup_eligible' => $record->backupEligible === null ? null : (int) $record->backupEligible,
                    'backup_status' => $record->backupStatus === null ? null : (int) $record->backupStatus,
                    'uv_initialized' => $record->uvInitialized === null ? null : (int) $record->uvInitialized,
                    'created_at' => $createdAt,
                    'id' => $existing['id'],
                    'user_id' => $userId,
                ]);
                if ($reactivate->rowCount() !== 1) {
                    throw new RuntimeException('The revoked passkey could not be reactivated.');
                }
            } else {
                $insert = $this->pdo->prepare(
                    'INSERT INTO webauthn_credentials
                     (id, user_id, credential_id_hash, credential_record_json, sign_count,
                      backup_eligible, backup_status, uv_initialized, created_at)
                     VALUES (:id, :user_id, :credential_hash, :record, :counter,
                             :backup_eligible, :backup_status, :uv_initialized, :created_at)'
                );
                $insert->execute([
                    'id' => self::uuid(),
                    'user_id' => $userId,
                    'credential_hash' => $credentialHash,
                    'record' => $recordJson,
                    'counter' => $record->counter,
                    'backup_eligible' => $record->backupEligible === null ? null : (int) $record->backupEligible,
                    'backup_status' => $record->backupStatus === null ? null : (int) $record->backupStatus,
                    'uv_initialized' => $record->uvInitialized === null ? null : (int) $record->uvInitialized,
                    'created_at' => $createdAt,
                ]);
            }

            $consume = $this->pdo->prepare(
                'UPDATE webauthn_challenges SET consumed_at = :consumed_at
                 WHERE id = :id AND consumed_at IS NULL'
            );
            $consume->execute(['consumed_at' => gmdate('Y-m-d H:i:s', $now), 'id' => $row['id']]);
            if ($consume->rowCount() !== 1) {
                throw new RuntimeException('The passkey registration challenge was already consumed.');
            }

            $this->recordEvent($userId, 'WEBAUTHN_CREDENTIAL_REGISTERED', $now);
            $this->pdo->commit();
            return true;
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((string) $exception->getCode() === '23000') {
                $this->consumeRegistrationChallenge($userId, $sessionId, hash('sha256', $challenge), $now);
                return false;
            }
            throw $exception;
        } catch (Throwable) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->consumeRegistrationChallenge($userId, $sessionId, hash('sha256', $challenge), $now);
            return false;
        }
    }

    /** @return array<string, mixed>|null */
    public function beginAuthentication(string $challengeToken, ?int $now = null): ?array
    {
        $now ??= time();
        if (preg_match('/\A[a-f0-9]{64}\z/D', $challengeToken) !== 1) {
            return null;
        }

        $query = $this->pdo->prepare(
            "SELECT a.id, a.user_id FROM auth_challenges a
             INNER JOIN users u ON u.id = a.user_id
             WHERE a.challenge_hash = :challenge_hash AND a.consumed_at IS NULL
               AND a.expires_at > :now AND a.attempts < 5
               AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL"
        );
        $query->execute([
            'challenge_hash' => TokenDigest::hash($challengeToken),
            'now' => gmdate('Y-m-d H:i:s', $now),
        ]);
        $challenge = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($challenge)) {
            return null;
        }

        $userId = (string) $challenge['user_id'];
        if ($this->mfaThrottle->isBlocked($userId, $now)) {
            return null;
        }
        $records = $this->activeCredentialRecords($userId);
        if ($records === []) {
            return null;
        }

        $challengeBytes = random_bytes(32);
        $descriptors = array_map(
            static fn (CredentialRecord $record): PublicKeyCredentialDescriptor => $record->getPublicKeyCredentialDescriptor(),
            $records
        );
        $options = PublicKeyCredentialRequestOptions::create(
            $challengeBytes,
            $this->configuration->rpId,
            $descriptors,
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            60000
        );

        return $this->storeChallenge(
            $userId,
            null,
            (string) $challenge['id'],
            'AUTHENTICATION',
            $challengeBytes,
            $options,
            $now
        );
    }

    public function completeAuthentication(
        string $challengeToken,
        string $credentialJson,
        ?int $now = null
    ): ?SessionGrant {
        $now ??= time();
        if (preg_match('/\A[a-f0-9]{64}\z/D', $challengeToken) !== 1 || strlen($credentialJson) > 32768) {
            return null;
        }

        try {
            $credential = $this->serializer->deserialize($credentialJson, PublicKeyCredential::class, 'json');
        } catch (Throwable) {
            return null;
        }
        if (!$credential instanceof PublicKeyCredential
            || !$credential->response instanceof AuthenticatorAssertionResponse
            || $credential->type !== PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY
            || $credential->rawId === '' || strlen($credential->rawId) > 1024) {
            return null;
        }

        $challenge = $credential->response->clientDataJSON->challenge;
        $challengeHash = hash('sha256', $challenge);
        $authHash = TokenDigest::hash($challengeToken);

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                "SELECT id, user_id, auth_challenge_id, options_json FROM webauthn_challenges
                 WHERE challenge_hash = :challenge_hash AND purpose = 'AUTHENTICATION'
                   AND consumed_at IS NULL AND expires_at > :now FOR UPDATE"
            );
            $query->execute([
                'challenge_hash' => $challengeHash,
                'now' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $webauthnChallenge = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($webauthnChallenge) || !is_string($webauthnChallenge['auth_challenge_id'])) {
                $this->pdo->rollBack();
                return null;
            }

            $authQuery = $this->pdo->prepare(
                "SELECT a.id, a.user_id, a.attempts FROM auth_challenges a
                 INNER JOIN users u ON u.id = a.user_id
                 WHERE a.id = :id AND a.challenge_hash = :challenge_hash
                   AND a.consumed_at IS NULL AND a.expires_at > :now AND a.attempts < 5
                   AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
                 FOR UPDATE"
            );
            $authQuery->execute([
                'id' => $webauthnChallenge['auth_challenge_id'],
                'challenge_hash' => $authHash,
                'now' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $authChallenge = $authQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($authChallenge)
                || !hash_equals((string) $authChallenge['user_id'], (string) $webauthnChallenge['user_id'])) {
                $date = gmdate('Y-m-d H:i:s', $now);
                $this->pdo->prepare(
                    'UPDATE webauthn_challenges SET consumed_at = :date
                     WHERE id = :id AND consumed_at IS NULL'
                )->execute(['date' => $date, 'id' => $webauthnChallenge['id']]);
                $this->recordEvent((string) $webauthnChallenge['user_id'], 'WEBAUTHN_MFA_CHALLENGE_MISMATCH', $now);
                $this->pdo->commit();
                return null;
            }

            $userId = (string) $authChallenge['user_id'];
            if ($this->mfaThrottle->isBlocked($userId, $now)) {
                $this->pdo->rollBack();
                return null;
            }

            $credentialQuery = $this->pdo->prepare(
                'SELECT id, credential_id_hash, credential_record_json, sign_count FROM webauthn_credentials
                 WHERE user_id = :user_id AND credential_id_hash = :credential_hash
                   AND revoked_at IS NULL FOR UPDATE'
            );
            $credentialQuery->execute([
                'user_id' => $userId,
                'credential_hash' => hash('sha256', $credential->rawId),
            ]);
            $stored = $credentialQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($stored)) {
                $this->pdo->rollBack();
                $this->recordFailedAuthentication($challengeHash, $authHash, $userId, $now);
                return null;
            }

            $record = $this->serializer->deserialize(
                (string) $stored['credential_record_json'],
                CredentialRecord::class,
                'json'
            );
            $options = $this->serializer->deserialize(
                (string) $webauthnChallenge['options_json'],
                PublicKeyCredentialRequestOptions::class,
                'json'
            );
            if (!$record instanceof CredentialRecord || !$options instanceof PublicKeyCredentialRequestOptions) {
                throw new RuntimeException('Stored passkey authentication data is invalid.');
            }
            if (!hash_equals((string) $stored['credential_id_hash'], hash('sha256', $record->publicKeyCredentialId))
                || !hash_equals($credential->rawId, $record->publicKeyCredentialId)) {
                throw new RuntimeException('The stored passkey credential identifier does not match its indexed account binding.');
            }
            if ($credential->response->clientDataJSON->crossOrigin
                || $credential->response->clientDataJSON->topOrigin !== null) {
                throw new RuntimeException('Cross-origin passkey authentication ceremonies are not supported.');
            }

            $responseUserHandle = $credential->response->userHandle;
            if (!hash_equals($userId, $record->userHandle)
                || ($responseUserHandle !== null && !hash_equals($record->userHandle, $responseUserHandle))) {
                throw new RuntimeException('The passkey user handle does not match its account.');
            }

            $previousCounter = (int) $stored['sign_count'];
            $record->counter = $previousCounter;
            $this->assertionValidator->check(
                $record,
                $credential->response,
                $options,
                $this->configuration->rpId,
                $record->userHandle
            );

            $currentCounter = $credential->response->authenticatorData->signCount;
            $counterDecision = AuthenticatorCounterPolicy::evaluate($previousCounter, $currentCounter);
            $counterAnomaly = $counterDecision['anomaly'];
            $record->counter = $counterDecision['stored_counter'];

            $updateCredential = $this->pdo->prepare(
                'UPDATE webauthn_credentials
                 SET credential_record_json = :record, sign_count = :counter,
                     backup_eligible = :backup_eligible, backup_status = :backup_status,
                     uv_initialized = :uv_initialized,
                     counter_anomaly_at = IF(:anomaly = 1, :anomaly_at, counter_anomaly_at),
                     last_used_at = :last_used_at
                 WHERE id = :id AND revoked_at IS NULL'
            );
            $date = gmdate('Y-m-d H:i:s', $now);
            $updateCredential->execute([
                'record' => $this->serializer->serialize($record, 'json'),
                'counter' => $record->counter,
                'backup_eligible' => $record->backupEligible === null ? null : (int) $record->backupEligible,
                'backup_status' => $record->backupStatus === null ? null : (int) $record->backupStatus,
                'uv_initialized' => $record->uvInitialized === null ? null : (int) $record->uvInitialized,
                'anomaly' => $counterAnomaly ? 1 : 0,
                'anomaly_at' => $date,
                'last_used_at' => $date,
                'id' => $stored['id'],
            ]);
            if ($updateCredential->rowCount() !== 1) {
                throw new RuntimeException('The passkey credential could not be updated.');
            }

            $consumeWebauthn = $this->pdo->prepare(
                'UPDATE webauthn_challenges SET consumed_at = :date WHERE id = :id AND consumed_at IS NULL'
            );
            $consumeWebauthn->execute(['date' => $date, 'id' => $webauthnChallenge['id']]);
            $consumeAuth = $this->pdo->prepare(
                'UPDATE auth_challenges SET consumed_at = :consumed_at, verified_at = :verified_at
                 WHERE id = :id AND consumed_at IS NULL'
            );
            $consumeAuth->execute(['consumed_at' => $date, 'verified_at' => $date, 'id' => $authChallenge['id']]);
            if ($consumeWebauthn->rowCount() !== 1 || $consumeAuth->rowCount() !== 1) {
                throw new RuntimeException('The passkey authentication challenge was already consumed.');
            }

            $this->mfaThrottle->clear($userId);
            $session = $this->sessions->createFromMfaChallenge($userId, (string) $authChallenge['id'], $now);
            $this->recordEvent($userId, 'WEBAUTHN_MFA_SUCCEEDED', $now);
            $this->pdo->commit();
            return $session;
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        } catch (Throwable) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->recordFailedAuthentication($challengeHash, $authHash, null, $now);
            return null;
        }
    }

    /** @return list<array{id: string, display_name: ?string, created_at: string, last_used_at: ?string, backup_eligible: ?bool, backup_status: ?bool}> */
    public function listCredentials(string $userId): array
    {
        $query = $this->pdo->prepare(
            'SELECT id, display_name, created_at, last_used_at, backup_eligible, backup_status
             FROM webauthn_credentials WHERE user_id = :user_id AND revoked_at IS NULL
             ORDER BY created_at ASC'
        );
        $query->execute(['user_id' => $userId]);
        $items = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'id' => (string) $row['id'],
                'display_name' => is_string($row['display_name']) ? $row['display_name'] : null,
                'created_at' => (string) $row['created_at'],
                'last_used_at' => is_string($row['last_used_at']) ? $row['last_used_at'] : null,
                'backup_eligible' => $row['backup_eligible'] === null ? null : (bool) $row['backup_eligible'],
                'backup_status' => $row['backup_status'] === null ? null : (bool) $row['backup_status'],
            ];
        }
        return $items;
    }

    public function revokeCredential(
        string $userId,
        string $sessionId,
        string $credentialRecordId,
        ?int $now = null
    ): bool {
        $now ??= time();
        if (preg_match('/\\A[0-9a-f-]{36}\\z/iD', $credentialRecordId) !== 1) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $session = $this->pdo->prepare(
                "SELECT s.id FROM auth_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 WHERE s.id = :session_id AND s.user_id = :user_id AND s.auth_level >= 2
                   AND s.revoked_at IS NULL AND s.expires_at > :now AND s.created_at >= :recent AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
                 FOR UPDATE"
            );
            $session->execute([
                'session_id' => $sessionId,
                'user_id' => $userId,
                'now' => gmdate('Y-m-d H:i:s', $now),
                'recent' => gmdate('Y-m-d H:i:s', $now - 300),
            ]);
            if (!is_string($session->fetchColumn())) {
                $this->pdo->rollBack();
                return false;
            }

            $userLock = $this->pdo->prepare('SELECT id FROM users WHERE id = :user_id FOR UPDATE');
            $userLock->execute(['user_id' => $userId]);
            if (!is_string($userLock->fetchColumn())) {
                $this->pdo->rollBack();
                return false;
            }

            $required = $this->pdo->prepare(
                'SELECT COUNT(*) FROM user_roles ur
                 INNER JOIN roles r ON r.id = ur.role_id
                 WHERE ur.user_id = :user_id AND r.mfa_required = 1'
            );
            $required->execute(['user_id' => $userId]);
            $activeFactors = $this->pdo->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM mfa_methods WHERE user_id = :user_id AND status = 'ACTIVE')
                    + (SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = :user_id2 AND revoked_at IS NULL)"
            );
            $activeFactors->execute(['user_id' => $userId, 'user_id2' => $userId]);
            if ((int) $required->fetchColumn() > 0 && (int) $activeFactors->fetchColumn() <= 1) {
                $this->pdo->rollBack();
                return false;
            }

            $date = gmdate('Y-m-d H:i:s', $now);
            $revoke = $this->pdo->prepare(
                'UPDATE webauthn_credentials SET revoked_at = :revoked_at, credential_record_json = :empty_record,
                 sign_count = 0, backup_eligible = NULL, backup_status = NULL,
                 uv_initialized = NULL, counter_anomaly_at = NULL, display_name = NULL
                 WHERE id = :id AND user_id = :user_id AND revoked_at IS NULL'
            );
            $revoke->execute([
                'revoked_at' => $date,
                'empty_record' => '{}',
                'id' => $credentialRecordId,
                'user_id' => $userId,
            ]);
            if ($revoke->rowCount() !== 1) {
                $this->pdo->rollBack();
                return false;
            }

            $this->pdo->prepare(
                'UPDATE webauthn_challenges SET consumed_at = :date
                 WHERE user_id = :user_id AND consumed_at IS NULL'
            )->execute(['date' => $date, 'user_id' => $userId]);
            $this->sessions->revokeAllForUser($userId, $now);
            $this->recordEvent($userId, 'WEBAUTHN_CREDENTIAL_REVOKED', $now);
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<CredentialRecord> */
    private function activeCredentialRecords(string $userId): array
    {
        $query = $this->pdo->prepare(
            'SELECT credential_id_hash, credential_record_json FROM webauthn_credentials
             WHERE user_id = :user_id AND revoked_at IS NULL ORDER BY created_at ASC'
        );
        $query->execute(['user_id' => $userId]);
        $records = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $record = $this->serializer->deserialize((string) $row['credential_record_json'], CredentialRecord::class, 'json');
            if ($record instanceof CredentialRecord
                && hash_equals((string) $row['credential_id_hash'], hash('sha256', $record->publicKeyCredentialId))) {
                $records[] = $record;
            }
        }
        return $records;
    }

    /**
     * @param PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options
     * @return array<string, mixed>
     */
    private function storeChallenge(
        string $userId,
        ?string $sessionId,
        ?string $authChallengeId,
        string $purpose,
        string $challenge,
        PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options,
        int $now
    ): array {
        (new WebAuthnChallengeRetentionService($this->pdo))->pruneDue($now);
        $json = $this->serializer->serialize($options, 'json');
        $statement = $this->pdo->prepare(
            'INSERT INTO webauthn_challenges
             (id, user_id, session_id, auth_challenge_id, purpose, challenge_hash, options_json, expires_at, created_at)
             VALUES (:id, :user_id, :session_id, :auth_challenge_id, :purpose, :challenge_hash, :options_json, :expires_at, :created_at)'
        );
        $statement->execute([
            'id' => self::uuid(),
            'user_id' => $userId,
            'session_id' => $sessionId,
            'auth_challenge_id' => $authChallengeId,
            'purpose' => $purpose,
            'challenge_hash' => hash('sha256', $challenge),
            'options_json' => $json,
            'expires_at' => gmdate('Y-m-d H:i:s', $now + 300),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
        ]);
        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    }

    private function consumeRegistrationChallenge(
        string $userId,
        string $sessionId,
        string $challengeHash,
        int $now
    ): void {
        $this->pdo->prepare(
            "UPDATE webauthn_challenges SET consumed_at = :date
             WHERE challenge_hash = :hash AND user_id = :user_id AND session_id = :session_id
               AND purpose = 'REGISTRATION' AND consumed_at IS NULL"
        )->execute([
            'date' => gmdate('Y-m-d H:i:s', $now),
            'hash' => $challengeHash,
            'user_id' => $userId,
            'session_id' => $sessionId,
        ]);
    }

    private function recordFailedAuthentication(
        string $challengeHash,
        string $authHash,
        ?string $knownUserId,
        int $now
    ): void {
        $query = $this->pdo->prepare(
            'SELECT id, user_id FROM auth_challenges
             WHERE challenge_hash = :challenge_hash AND consumed_at IS NULL
               AND expires_at > :now AND attempts < 5'
        );
        $query->execute([
            'challenge_hash' => $authHash,
            'now' => gmdate('Y-m-d H:i:s', $now),
        ]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }
        $userId = $knownUserId ?? (string) $row['user_id'];
        $this->mfaThrottle->recordFailure($userId, $now);
        $this->pdo->prepare(
            'UPDATE auth_challenges SET attempts = attempts + 1,
             consumed_at = IF(attempts + 1 >= 5, :date, consumed_at)
             WHERE id = :id AND consumed_at IS NULL'
        )->execute(['date' => gmdate('Y-m-d H:i:s', $now), 'id' => $row['id']]);
        $this->pdo->prepare(
            'UPDATE webauthn_challenges SET consumed_at = :date
             WHERE challenge_hash = :challenge_hash AND consumed_at IS NULL'
        )->execute(['date' => gmdate('Y-m-d H:i:s', $now), 'challenge_hash' => $challengeHash]);
        $this->recordEvent($userId, 'WEBAUTHN_MFA_FAILED', $now);
    }

    private function recordEvent(string $userId, string $event, int $now): void
    {
        if ($this->events !== null) {
            $this->events->record($event, $userId);
            return;
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO security_events (user_id, event_code, created_at)
             VALUES (:user_id, :event_code, :created_at)'
        );
        $statement->execute([
            'user_id' => $userId,
            'event_code' => $event,
            'created_at' => gmdate('Y-m-d H:i:s', $now),
        ]);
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
