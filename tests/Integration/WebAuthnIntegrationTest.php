<?php

declare(strict_types=1);

use ParagonIE\ConstantTime\Base64UrlSafe;
use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Identity\AccountService;
use Talyvane\Identity\IdentityNotifier;
use Talyvane\Identity\MfaAttemptThrottle;
use Talyvane\Identity\Security\PasswordHasher;
use Talyvane\Identity\Security\TokenDigest;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Identity\WebAuthn\WebAuthnConfiguration;
use Talyvane\Identity\WebAuthn\WebAuthnService;
use Talyvane\Identity\WebAuthn\WebAuthnChallengeRetentionService;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\TrustPath\EmptyTrustPath;
use Symfony\Component\Uid\Uuid;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'creates session-bound passkey registration options and fails closed without an enrolled credential' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();

        $uuid = static function (): string {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
            $hex = bin2hex($bytes);
            return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
        };

        $userId = $uuid();
        $now = time();
        $date = gmdate('Y-m-d H:i:s', $now);
        $email = 'webauthn-' . bin2hex(random_bytes(5)) . '@example.test';
        $password = 'PasskeyTest-Long-Password-2026!';
        $passwordHasher = new PasswordHasher();

        try {
            $insertUser = $pdo->prepare(
                "INSERT INTO users (id, email, email_normalized, password_hash, status, email_verified_at, created_at, updated_at)
                 VALUES (:id, :email, :normalized, :password, 'ACTIVE', :verified, :created, :updated)"
            );
            $insertUser->execute([
                'id' => $userId,
                'email' => $email,
                'normalized' => strtolower($email),
                'password' => $passwordHasher->hash($password),
                'verified' => $date,
                'created' => $date,
                'updated' => $date,
            ]);

            $authChallengeId = $uuid();
            $authToken = TokenDigest::generate();
            $insertChallenge = $pdo->prepare(
                'INSERT INTO auth_challenges (id, user_id, challenge_hash, attempts, expires_at, consumed_at, verified_at, created_at)
                 VALUES (:id, :user_id, :hash, 0, :expires, :consumed, :verified, :created)'
            );
            $insertChallenge->execute([
                'id' => $authChallengeId,
                'user_id' => $userId,
                'hash' => TokenDigest::hash($authToken),
                'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                'consumed' => $date,
                'verified' => $date,
                'created' => $date,
            ]);

            $sessions = new SessionService($pdo);
            $grant = $sessions->createFromMfaChallenge($userId, $authChallengeId, $now);
            $sessionIdentity = $sessions->authenticate($grant->sessionToken, $now);
            if ($sessionIdentity === null) {
                throw new RuntimeException('The elevated test session could not be resolved.');
            }
            $sessionId = $sessionIdentity->sessionId;
            $service = new WebAuthnService(
                $pdo,
                WebAuthnConfiguration::fromValues(true, 'example.test', 'https://example.test'),
                $sessions,
                new MfaAttemptThrottle($pdo)
            );

            $options = $service->beginRegistration($userId, $sessionId, $now);
            if (($options['rp']['name'] ?? null) !== 'Maison Privé'
                || ($options['rp']['id'] ?? null) !== 'example.test'
                || ($options['attestation'] ?? null) !== 'none'
                || ($options['authenticatorSelection']['userVerification'] ?? null) !== 'required'
                || ($options['authenticatorSelection']['residentKey'] ?? null) !== 'required'
                || !is_string($options['challenge'] ?? null)) {
                throw new RuntimeException('Passkey creation options must require UV, discoverable credentials and none attestation.');
            }

            try {
                $service->beginRegistration($userId, $sessionId, $now + 301);
                throw new RuntimeException('A stale auth-level-2 session was allowed to add a passkey.');
            } catch (RuntimeException $exception) {
                if (!str_contains($exception->getMessage(), 'Recent MFA authentication')) {
                    throw $exception;
                }
            }

            $challengeBytes = Base64UrlSafe::decodeNoPadding($options['challenge']);
            $storedChallenge = $pdo->prepare(
                "SELECT session_id, purpose, challenge_hash, expires_at FROM webauthn_challenges
                 WHERE challenge_hash = :hash"
            );
            $storedChallenge->execute(['hash' => hash('sha256', $challengeBytes)]);
            $stored = $storedChallenge->fetch();
            if (!is_array($stored)
                || $stored['session_id'] !== $sessionId
                || $stored['purpose'] !== 'REGISTRATION'
                || !hash_equals((string) $stored['challenge_hash'], hash('sha256', $challengeBytes))
                || strtotime((string) $stored['expires_at']) <= $now) {
                throw new RuntimeException('Registration challenge must be short-lived and bound to the authenticated session.');
            }

            $loginChallengeId = $uuid();
            $loginToken = TokenDigest::generate();
            $insertChallenge->execute([
                'id' => $loginChallengeId,
                'user_id' => $userId,
                'hash' => TokenDigest::hash($loginToken),
                'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                'consumed' => null,
                'verified' => null,
                'created' => $date,
            ]);
            if ($service->beginAuthentication($loginToken, $now) !== null) {
                throw new RuntimeException('A user without an enrolled passkey must not receive WebAuthn MFA options.');
            }
            if ($service->completeRegistration($userId, $sessionId, '{invalid-json', $now)) {
                throw new RuntimeException('Malformed browser credential data must be rejected.');
            }

            $serializer = (new WebauthnSerializerFactory(new AttestationStatementSupportManager()))->create();
            $credentialId = random_bytes(32);
            $record = CredentialRecord::create(
                $credentialId,
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                [],
                'none',
                EmptyTrustPath::create(),
                Uuid::v4(),
                'test-public-key',
                $userId,
                0,
                null,
                false,
                false,
                true
            );
            $credentialRecordId = $uuid();
            $pdo->prepare(
                'INSERT INTO webauthn_credentials
                 (id, user_id, credential_id_hash, credential_record_json, sign_count, created_at)
                 VALUES (:id, :user_id, :hash, :record, 0, :created)'
            )->execute([
                'id' => $credentialRecordId,
                'user_id' => $userId,
                'hash' => hash('sha256', $credentialId),
                'record' => $serializer->serialize($record, 'json'),
                'created' => $date,
            ]);

            $passkeyOptions = $service->beginAuthentication($loginToken, $now);
            if (!is_array($passkeyOptions)
                || ($passkeyOptions['rpId'] ?? null) !== 'example.test'
                || ($passkeyOptions['userVerification'] ?? null) !== 'required'
                || count($passkeyOptions['allowCredentials'] ?? []) !== 1) {
                throw new RuntimeException('An enrolled passkey must be offered as a required-verification MFA factor.');
            }

            $notifier = new class implements IdentityNotifier {
                public function sendEmailVerification(string $email, string $token): void {}
                public function sendPasswordReset(string $email, string $token): void {}
            };
            $accounts = new AccountService($pdo, $passwordHasher, $notifier, $sessions);
            $attempt = $accounts->authenticate($email, $password);
            if (!$attempt->authenticated || !$attempt->requiresMfa || !$attempt->mfaEnrolled) {
                throw new RuntimeException('A passkey-only account must be recognized as enrolled in MFA.');
            }

            $roleQuery = $pdo->prepare("SELECT id FROM roles WHERE role_slug = 'super_admin' LIMIT 1");
            $roleQuery->execute();
            $roleId = $roleQuery->fetchColumn();
            if (!is_string($roleId) && !is_int($roleId)) {
                throw new RuntimeException('The super-admin role fixture is unavailable.');
            }
            $pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 VALUES (:user_id, :role_id, 'global', NULL)"
            )->execute(['user_id' => $userId, 'role_id' => (int) $roleId]);
            if ($service->revokeCredential($userId, $sessionId, $credentialRecordId, $now)) {
                throw new RuntimeException('A privileged account must not revoke its last active MFA factor.');
            }
            $pdo->prepare('DELETE FROM user_roles WHERE user_id = :user_id')->execute(['user_id' => $userId]);
            if (!$service->revokeCredential($userId, $sessionId, $credentialRecordId, $now)) {
                throw new RuntimeException('A non-privileged account must be able to revoke its passkey.');
            }
            if ($service->listCredentials($userId) !== []) {
                throw new RuntimeException('A revoked passkey must disappear from the active credential inventory.');
            }
            $pending = $pdo->prepare(
                'SELECT COUNT(*) FROM webauthn_challenges WHERE user_id = :user_id AND consumed_at IS NULL'
            );
            $pending->execute(['user_id' => $userId]);
            if ((int) $pending->fetchColumn() !== 0) {
                throw new RuntimeException('Passkey revocation must invalidate outstanding ceremonies.');
            }

            $expiredAt = gmdate('Y-m-d H:i:s', $now - 90000);
            $retentionInsert = $pdo->prepare(
                'INSERT INTO webauthn_challenges
                 (id, user_id, purpose, challenge_hash, options_json, expires_at, created_at)
                 VALUES (:id, :user_id, :purpose, :hash, :options, :expires, :created)'
            );
            $retentionInsert->execute([
                'id' => $uuid(),
                'user_id' => $userId,
                'purpose' => 'AUTHENTICATION',
                'hash' => hash('sha256', random_bytes(32)),
                'options' => '{}',
                'expires' => $expiredAt,
                'created' => $expiredAt,
            ]);
            $pruned = (new WebAuthnChallengeRetentionService($pdo))->pruneDue($now);
            if ($pruned !== 1) {
                throw new RuntimeException('The retention service must prune expired challenge payloads.');
            }
        } finally {
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $userId]);
        }
    },
];
