<?php

declare(strict_types=1);

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\AccountService;
use Talyvane\Identity\AuthenticationService;
use Talyvane\Identity\Http\IdentityHttpController;
use Talyvane\Identity\IdentityNotifier;
use Talyvane\Identity\LoginThrottle;
use Talyvane\Identity\MfaAttemptThrottle;
use Talyvane\Identity\Mfa\MfaService;
use Talyvane\Identity\Security\PasswordHasher;
use Talyvane\Identity\Session\SessionCookie;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Identity\Security\TokenDigest;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Identity\WebAuthn\WebAuthnConfiguration;
use Talyvane\Identity\WebAuthn\WebAuthnService;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\TrustPath\EmptyTrustPath;
use Symfony\Component\Uid\Uuid;
use Talyvane\Identity\WebAuthn\WebAuthnChallengeRetentionService;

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
                new MfaAttemptThrottle($pdo, 10)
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

            $privateKey = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
            ]);
            if (!$privateKey instanceof OpenSSLAsymmetricKey) {
                throw new RuntimeException('The software authenticator could not create an ES256 key pair.');
            }
            $keyDetails = openssl_pkey_get_details($privateKey);
            if (!is_array($keyDetails) || !isset($keyDetails['ec']['x'], $keyDetails['ec']['y'])) {
                throw new RuntimeException('The software authenticator public key is unavailable.');
            }
            $credentialId = random_bytes(32);
            $coordinateX = str_pad($keyDetails['ec']['x'], 32, "\0", STR_PAD_LEFT);
            $coordinateY = str_pad($keyDetails['ec']['y'], 32, "\0", STR_PAD_LEFT);
            $cosePublicKey = MapObject::create()
                ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
                ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
                ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
                ->add(NegativeIntegerObject::create(-2), ByteStringObject::create($coordinateX))
                ->add(NegativeIntegerObject::create(-3), ByteStringObject::create($coordinateY));
            $authenticatorData = hash('sha256', 'example.test', true)
                . chr(0x45)
                . pack('N', 0)
                . str_repeat("\0", 16)
                . pack('n', strlen($credentialId))
                . $credentialId
                . (string) $cosePublicKey;
            $attestationObject = MapObject::create()
                ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
                ->add(TextStringObject::create('attStmt'), MapObject::create())
                ->add(TextStringObject::create('authData'), ByteStringObject::create($authenticatorData));
            $registrationClientData = json_encode([
                'type' => 'webauthn.create',
                'challenge' => $options['challenge'],
                'origin' => 'https://example.test',
                'crossOrigin' => false,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $registrationResponse = json_encode([
                'id' => Base64UrlSafe::encodeUnpadded($credentialId),
                'rawId' => Base64UrlSafe::encodeUnpadded($credentialId),
                'type' => 'public-key',
                'response' => [
                    'clientDataJSON' => Base64UrlSafe::encodeUnpadded($registrationClientData),
                    'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $attestationObject),
                ],
            ], JSON_THROW_ON_ERROR);
            if (!$service->completeRegistration($userId, $sessionId, $registrationResponse, $now)) {
                throw new RuntimeException('A correctly signed none-attestation passkey registration should succeed.');
            }
            if ($service->completeRegistration($userId, $sessionId, $registrationResponse, $now)) {
                throw new RuntimeException('A passkey registration challenge must not be reusable.');
            }
            $credentialRecordQuery = $pdo->prepare(
                'SELECT id FROM webauthn_credentials WHERE user_id = :user_id AND credential_id_hash = :hash AND revoked_at IS NULL'
            );
            $credentialRecordQuery->execute([
                'user_id' => $userId,
                'hash' => hash('sha256', $credentialId),
            ]);
            $credentialRecordId = $credentialRecordQuery->fetchColumn();
            if (!is_string($credentialRecordId)) {
                throw new RuntimeException('The verified passkey credential was not persisted to its owning account.');
            }

            $notifier = new class implements IdentityNotifier {
                public function sendEmailVerification(string $email, string $token): void {}
                public function sendPasswordReset(string $email, string $token): void {}
            };
            $passwordHasher = new PasswordHasher();
            $accounts = new AccountService($pdo, $passwordHasher, $notifier, $sessions);
            $mfaKey = bin2hex(random_bytes(32));
            putenv('APP_KEY=' . $mfaKey);
            $mfa = new MfaService($pdo, $mfaKey, $sessions);
            $loginThrottle = new LoginThrottle($pdo, bin2hex(random_bytes(32)));
            $authentication = new AuthenticationService(
                $pdo,
                $accounts,
                $sessions,
                $mfa,
                $loginThrottle,
                new MfaAttemptThrottle($pdo)
            );
            $identityController = new IdentityHttpController(
                $accounts,
                $authentication,
                $sessions,
                $mfa,
                $loginThrottle,
                'https://example.test',
                $service
            );
            $identityRouter = new Router();
            $identityController->register($identityRouter);
            $originalCookies = $_COOKIE;
            $originalPost = $_POST;
            $originalServer = $_SERVER;
            try {
                $_COOKIE = [SessionCookie::name(true) => $grant->sessionToken];
                $_SERVER['HTTP_ORIGIN'] = 'https://example.test';
                $registrationChallengeCount = $pdo->prepare(
                    "SELECT COUNT(*) FROM webauthn_challenges WHERE user_id=:user AND purpose='REGISTRATION'"
                );
                $registrationChallengeCount->execute(['user' => $userId]);
                $challengeCountBefore = (int) $registrationChallengeCount->fetchColumn();

                $_POST = ['_csrf' => 'invalid-session-csrf'];
                $missingSessionCsrf = $identityRouter->dispatch(
                    Request::create('POST', '/account/mfa/webauthn/register/options')
                );
                if ($missingSessionCsrf->status() !== 401) {
                    throw new RuntimeException('Passkey registration options must reject a missing or invalid session CSRF token.');
                }

                $validSessionCsrf = $sessions->issueCsrfToken($grant->sessionToken, time());
                if (!is_string($validSessionCsrf)) {
                    throw new RuntimeException('The elevated session must be able to issue a session-bound CSRF token for the HTTP passkey flow.');
                }
                $_POST = ['_csrf' => $validSessionCsrf];
                $_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
                $wrongOrigin = $identityRouter->dispatch(
                    Request::create('POST', '/account/mfa/webauthn/register/options')
                );
                if ($wrongOrigin->status() !== 401) {
                    throw new RuntimeException('Passkey registration options must reject a cross-origin request.');
                }

                $_SERVER['HTTP_ORIGIN'] = 'https://example.test';
                $validRegistrationOptions = $identityRouter->dispatch(
                    Request::create('POST', '/account/mfa/webauthn/register/options')
                );
                $validRegistrationBody = json_decode($validRegistrationOptions->body(), true);
                if ($validRegistrationOptions->status() !== 200
                    || !is_array($validRegistrationBody)
                    || ($validRegistrationBody['status'] ?? null) !== 'PASSKEY_REGISTRATION_OPTIONS') {
                    throw new RuntimeException(
                        'A same-origin, session-CSRF-protected passkey registration request should succeed; received '
                        . $validRegistrationOptions->status() . ' ' . $validRegistrationOptions->body()
                    );
                }

                $_POST = ['credential_id' => $credentialRecordId, '_csrf' => 'invalid-session-csrf'];
                $rejectedRevoke = $identityRouter->dispatch(
                    Request::create('POST', '/account/mfa/webauthn/revoke')
                );
                $credentialState = $pdo->prepare('SELECT revoked_at FROM webauthn_credentials WHERE id=:id');
                $credentialState->execute(['id' => $credentialRecordId]);
                if ($rejectedRevoke->status() !== 401 || $credentialState->fetchColumn() !== null) {
                    throw new RuntimeException('A CSRF-invalid request must not revoke an enrolled passkey.');
                }

                $_COOKIE = [];
                $_POST = [];
                $_SERVER['HTTP_ORIGIN'] = 'https://example.test';
                $anonymousCsrfRejected = $identityRouter->dispatch(
                    Request::create('POST', '/account/mfa/webauthn/options')
                );
                if ($anonymousCsrfRejected->status() !== 403) {
                    throw new RuntimeException('Anonymous passkey MFA options must require the anonymous CSRF cookie and token.');
                }

                $registrationChallengeCount->execute(['user' => $userId]);
                if ((int) $registrationChallengeCount->fetchColumn() !== $challengeCountBefore + 1) {
                    throw new RuntimeException('Only the valid same-origin, CSRF-protected registration request may create a challenge.');
                }
            } finally {
                $_COOKIE = $originalCookies;
                $_POST = $originalPost;
                $_SERVER = $originalServer;
            }

            $crossOriginRegistrationOptions = $service->beginRegistration($userId, $sessionId, $now);
            $crossOriginCredentialId = random_bytes(32);
            $crossOriginAuthData = hash('sha256', 'example.test', true)
                . chr(0x45)
                . pack('N', 0)
                . str_repeat("\0", 16)
                . pack('n', strlen($crossOriginCredentialId))
                . $crossOriginCredentialId
                . (string) $cosePublicKey;
            $crossOriginAttestationObject = MapObject::create()
                ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
                ->add(TextStringObject::create('attStmt'), MapObject::create())
                ->add(TextStringObject::create('authData'), ByteStringObject::create($crossOriginAuthData));
            $crossOriginClientData = json_encode([
                'type' => 'webauthn.create',
                'challenge' => $crossOriginRegistrationOptions['challenge'],
                'origin' => 'https://example.test',
                'crossOrigin' => true,
                'topOrigin' => 'https://evil.example',
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $crossOriginRegistration = json_encode([
                'id' => Base64UrlSafe::encodeUnpadded($crossOriginCredentialId),
                'rawId' => Base64UrlSafe::encodeUnpadded($crossOriginCredentialId),
                'type' => 'public-key',
                'response' => [
                    'clientDataJSON' => Base64UrlSafe::encodeUnpadded($crossOriginClientData),
                    'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $crossOriginAttestationObject),
                ],
            ], JSON_THROW_ON_ERROR);
            if ($service->completeRegistration($userId, $sessionId, $crossOriginRegistration, $now)) {
                throw new RuntimeException('Cross-origin iframe contexts must not register passkeys.');
            }
            $crossOriginChallengeBytes = Base64UrlSafe::decodeNoPadding($crossOriginRegistrationOptions['challenge']);
            $crossOriginChallengeQuery = $pdo->prepare(
                'SELECT consumed_at FROM webauthn_challenges WHERE challenge_hash = :hash'
            );
            $crossOriginChallengeQuery->execute(['hash' => hash('sha256', $crossOriginChallengeBytes)]);
            if (!is_string($crossOriginChallengeQuery->fetchColumn())) {
                throw new RuntimeException('A rejected cross-origin registration must consume its challenge.');
            }

            $passkeyOptions = $service->beginAuthentication($loginToken, $now);
            if (!is_array($passkeyOptions)
                || ($passkeyOptions['rpId'] ?? null) !== 'example.test'
                || ($passkeyOptions['userVerification'] ?? null) !== 'required'
                || count($passkeyOptions['allowCredentials'] ?? []) !== 1) {
                throw new RuntimeException('An enrolled passkey must be offered as a required-verification MFA factor.');
            }

            $buildAssertion = static function (
                string $challenge,
                string $origin,
                string $rpId,
                string $credentialId,
                OpenSSLAsymmetricKey $signingKey,
                bool $userVerified = true,
                bool $corruptSignature = false,
                ?string $userHandle = null,
                bool $crossOrigin = false,
                ?string $topOrigin = null,
                int $counter = 0,
            ): string {
                $clientDataValues = [
                    'type' => 'webauthn.get',
                    'challenge' => $challenge,
                    'origin' => $origin,
                    'crossOrigin' => $crossOrigin,
                ];
                if ($topOrigin !== null) {
                    $clientDataValues['topOrigin'] = $topOrigin;
                }
                $clientData = json_encode($clientDataValues, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $authenticatorData = hash('sha256', $rpId, true)
                    . ($userVerified ? chr(0x05) : chr(0x01))
                    . pack('N', $counter);
                $signature = '';
                if (!openssl_sign(
                    $authenticatorData . hash('sha256', $clientData, true),
                    $signature,
                    $signingKey,
                    OPENSSL_ALGO_SHA256
                )) {
                    throw new RuntimeException('The software authenticator could not sign an assertion.');
                }
                if ($corruptSignature) {
                    $signature = random_bytes(strlen($signature));
                }
                return json_encode([
                    'id' => Base64UrlSafe::encodeUnpadded($credentialId),
                    'rawId' => Base64UrlSafe::encodeUnpadded($credentialId),
                    'type' => 'public-key',
                    'response' => [
                        'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                        'authenticatorData' => Base64UrlSafe::encodeUnpadded($authenticatorData),
                        'signature' => Base64UrlSafe::encodeUnpadded($signature),
                        'userHandle' => $userHandle,
                    ],
                ], JSON_THROW_ON_ERROR);
            };
            $validAssertion = $buildAssertion(
                $passkeyOptions['challenge'],
                'https://example.test',
                'example.test',
                $credentialId,
                $privateKey,
                counter: 5
            );
            $passkeyGrant = $service->completeAuthentication($loginToken, $validAssertion, $now);
            if ($passkeyGrant === null) {
                throw new RuntimeException('A correctly signed and user-verified passkey assertion should complete MFA.');
            }
            $passkeyIdentity = $sessions->authenticate($passkeyGrant->sessionToken, $now);
            if ($passkeyIdentity === null || $passkeyIdentity->userId !== $userId || $passkeyIdentity->authLevel !== 2) {
                throw new RuntimeException('A verified passkey assertion must issue an account-bound auth-level-2 session.');
            }
            if ($service->completeAuthentication($loginToken, $validAssertion, $now) !== null) {
                throw new RuntimeException('A passkey MFA assertion challenge must not be replayable.');
            }

            $counterToken = TokenDigest::generate();
            $insertChallenge->execute([
                'id' => $uuid(),
                'user_id' => $userId,
                'hash' => TokenDigest::hash($counterToken),
                'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                'consumed' => null,
                'verified' => null,
                'created' => $date,
            ]);
            $counterOptions = $service->beginAuthentication($counterToken, $now);
            if (!is_array($counterOptions)) {
                throw new RuntimeException('A new passkey challenge should be available for authenticator counter policy testing.');
            }
            $regressedCounterAssertion = $buildAssertion(
                $counterOptions['challenge'],
                'https://example.test',
                'example.test',
                $credentialId,
                $privateKey,
                counter: 3
            );
            if ($service->completeAuthentication($counterToken, $regressedCounterAssertion, $now) === null) {
                throw new RuntimeException('A non-monotonic authenticator counter must be recorded as a signal, not treated as proof of cloning.');
            }
            $counterState = $pdo->prepare(
                'SELECT sign_count, counter_anomaly_at FROM webauthn_credentials WHERE id=:id'
            );
            $counterState->execute(['id' => $credentialRecordId]);
            $counterRow = $counterState->fetch(PDO::FETCH_ASSOC);
            if (!is_array($counterRow) || (int) $counterRow['sign_count'] !== 5
                || !is_string($counterRow['counter_anomaly_at'])) {
                throw new RuntimeException('A regressed non-zero authenticator counter must preserve the stored maximum and record an anomaly.');
            }

            $tamperToken = TokenDigest::generate();
            $insertChallenge->execute([
                'id' => $uuid(),
                'user_id' => $userId,
                'hash' => TokenDigest::hash($tamperToken),
                'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                'consumed' => null,
                'verified' => null,
                'created' => $date,
            ]);
            $tamperOptions = $service->beginAuthentication($tamperToken, $now);
            if (!is_array($tamperOptions)) {
                throw new RuntimeException('A new challenge should be available for stored credential binding tests.');
            }
            $storedRecordQuery = $pdo->prepare('SELECT credential_record_json FROM webauthn_credentials WHERE id=:id');
            $storedRecordQuery->execute(['id' => $credentialRecordId]);
            $originalRecordJson = $storedRecordQuery->fetchColumn();
            if (!is_string($originalRecordJson)) {
                throw new RuntimeException('The registered credential record could not be read for integrity testing.');
            }
            $tamperedRecord = CredentialRecord::create(
                random_bytes(32),
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                [],
                'none',
                EmptyTrustPath::create(),
                Uuid::v4(),
                (string) $cosePublicKey,
                $userId,
                5,
                null,
                false,
                false,
                true
            );
            $credentialSerializer = (new WebauthnSerializerFactory(new AttestationStatementSupportManager()))->create();
            try {
                $pdo->prepare('UPDATE webauthn_credentials SET credential_record_json=:record WHERE id=:id')
                    ->execute([
                        'record' => $credentialSerializer->serialize($tamperedRecord, 'json'),
                        'id' => $credentialRecordId,
                    ]);
                $tamperedAssertion = $buildAssertion(
                    $tamperOptions['challenge'],
                    'https://example.test',
                    'example.test',
                    $credentialId,
                    $privateKey,
                    counter: 5
                );
                if ($service->completeAuthentication($tamperToken, $tamperedAssertion, $now) !== null) {
                    throw new RuntimeException('A stored credential record whose ID differs from its indexed digest must not authenticate.');
                }
            } finally {
                $pdo->prepare('UPDATE webauthn_credentials SET credential_record_json=:record WHERE id=:id')
                    ->execute(['record' => $originalRecordJson, 'id' => $credentialRecordId]);
            }

            $suspendedToken = TokenDigest::generate();
            $insertChallenge->execute([
                'id' => $uuid(),
                'user_id' => $userId,
                'hash' => TokenDigest::hash($suspendedToken),
                'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                'consumed' => null,
                'verified' => null,
                'created' => $date,
            ]);
            $suspendedOptions = $service->beginAuthentication($suspendedToken, $now);
            if (!is_array($suspendedOptions)) {
                throw new RuntimeException('An active account should receive a passkey challenge before suspension.');
            }
            $suspendedAssertion = $buildAssertion(
                $suspendedOptions['challenge'],
                'https://example.test',
                'example.test',
                $credentialId,
                $privateKey
            );
            $pdo->prepare("UPDATE users SET status='SUSPENDED' WHERE id=:id")->execute(['id' => $userId]);
            $suspendedResult = $service->completeAuthentication($suspendedToken, $suspendedAssertion, $now);
            $pdo->prepare("UPDATE users SET status='ACTIVE' WHERE id=:id")->execute(['id' => $userId]);
            $suspendedChallengeBytes = Base64UrlSafe::decodeNoPadding($suspendedOptions['challenge']);
            $suspendedChallengeQuery = $pdo->prepare(
                'SELECT consumed_at FROM webauthn_challenges WHERE challenge_hash=:hash'
            );
            $suspendedChallengeQuery->execute(['hash' => hash('sha256', $suspendedChallengeBytes)]);
            if ($suspendedResult !== null || !is_string($suspendedChallengeQuery->fetchColumn())) {
                throw new RuntimeException('Account suspension during a passkey ceremony must reject and consume the challenge.');
            }

            $expiredToken = TokenDigest::generate();
            $insertChallenge->execute([
                'id' => $uuid(),
                'user_id' => $userId,
                'hash' => TokenDigest::hash($expiredToken),
                'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                'consumed' => null,
                'verified' => null,
                'created' => $date,
            ]);
            $expiredOptions = $service->beginAuthentication($expiredToken, $now);
            if (!is_array($expiredOptions)
                || $service->completeAuthentication(
                    $expiredToken,
                    $buildAssertion($expiredOptions['challenge'], 'https://example.test', 'example.test', $credentialId, $privateKey),
                    $now + 301
                ) !== null) {
                throw new RuntimeException('An expired passkey challenge must not authenticate an account.');
            }

            $failureCases = [
                'wrong origin',
                'wrong RP ID',
                'invalid signature',
                'wrong user handle',
                'missing user verification',
                'credential substitution',
                'cross-origin context',
            ];
            foreach ($failureCases as $caseName) {
                $failedToken = TokenDigest::generate();
                $insertChallenge->execute([
                    'id' => $uuid(),
                    'user_id' => $userId,
                    'hash' => TokenDigest::hash($failedToken),
                    'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                    'consumed' => null,
                    'verified' => null,
                    'created' => $date,
                ]);
                $failedOptions = $service->beginAuthentication($failedToken, $now);
                if (!is_array($failedOptions)) {
                    throw new RuntimeException('A fresh authentication challenge was not issued for negative test: ' . $caseName);
                }
                $badAssertion = $buildAssertion(
                    $failedOptions['challenge'],
                    $caseName === 'wrong origin' ? 'https://evil.example' : 'https://example.test',
                    str_contains($caseName, 'RP ID') ? 'evil.example' : 'example.test',
                    $caseName === 'credential substitution' ? random_bytes(32) : $credentialId,
                    $privateKey,
                    $caseName !== 'missing user verification',
                    $caseName === 'invalid signature',
                    $caseName === 'wrong user handle' ? Base64UrlSafe::encodeUnpadded('another-account') : null,
                    $caseName === 'cross-origin context',
                    $caseName === 'cross-origin context' ? 'https://evil.example' : null
                );
                if ($service->completeAuthentication($failedToken, $badAssertion, $now) !== null) {
                    throw new RuntimeException('The WebAuthn verifier accepted a negative case: ' . $caseName);
                }
                $failedChallengeBytes = Base64UrlSafe::decodeNoPadding($failedOptions['challenge']);
                $failedChallengeQuery = $pdo->prepare(
                    'SELECT consumed_at FROM webauthn_challenges WHERE challenge_hash = :hash'
                );
                $failedChallengeQuery->execute(['hash' => hash('sha256', $failedChallengeBytes)]);
                if (!is_string($failedChallengeQuery->fetchColumn())) {
                    throw new RuntimeException('A rejected assertion must consume its WebAuthn challenge: ' . $caseName);
                }
                $failedAuthQuery = $pdo->prepare(
                    'SELECT attempts FROM auth_challenges WHERE challenge_hash = :hash'
                );
                $failedAuthQuery->execute(['hash' => TokenDigest::hash($failedToken)]);
                if ((int) $failedAuthQuery->fetchColumn() !== 1) {
                    throw new RuntimeException('A rejected assertion must count against the persistent MFA attempt limit: ' . $caseName);
                }
            }

            // A registration started below the limit must still be rejected if other requests fill the account
            // before the browser returns its attestation response.
            $pendingRegistrationOptions = $service->beginRegistration($userId, $sessionId, $now);
            $credentialSerializer = (new WebauthnSerializerFactory(new AttestationStatementSupportManager()))->create();
            $extraCredentialIds = [];
            for ($index = 0; $index < 4; ++$index) {
                $extraCredentialId = random_bytes(32);
                $extraCredentialIds[] = $extraCredentialId;
                $extraRecord = CredentialRecord::create(
                    $extraCredentialId,
                    PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                    [],
                    'none',
                    EmptyTrustPath::create(),
                    Uuid::v4(),
                    (string) $cosePublicKey,
                    $userId,
                    0
                );
                $pdo->prepare(
                    'INSERT INTO webauthn_credentials
                     (id, user_id, credential_id_hash, credential_record_json, sign_count, created_at)
                     VALUES (:id, :user_id, :hash, :record, 0, :created)'
                )->execute([
                    'id' => $uuid(),
                    'user_id' => $userId,
                    'hash' => hash('sha256', $extraCredentialId),
                    'record' => $credentialSerializer->serialize($extraRecord, 'json'),
                    'created' => $date,
                ]);
            }
            $secondCredentialId = random_bytes(32);
            $secondAuthData = hash('sha256', 'example.test', true)
                . chr(0x45)
                . pack('N', 0)
                . str_repeat("\0", 16)
                . pack('n', strlen($secondCredentialId))
                . $secondCredentialId
                . (string) $cosePublicKey;
            $secondAttestationObject = MapObject::create()
                ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
                ->add(TextStringObject::create('attStmt'), MapObject::create())
                ->add(TextStringObject::create('authData'), ByteStringObject::create($secondAuthData));
            $secondClientData = json_encode([
                'type' => 'webauthn.create',
                'challenge' => $pendingRegistrationOptions['challenge'],
                'origin' => 'https://example.test',
                'crossOrigin' => false,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $secondRegistration = json_encode([
                'id' => Base64UrlSafe::encodeUnpadded($secondCredentialId),
                'rawId' => Base64UrlSafe::encodeUnpadded($secondCredentialId),
                'type' => 'public-key',
                'response' => [
                    'clientDataJSON' => Base64UrlSafe::encodeUnpadded($secondClientData),
                    'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $secondAttestationObject),
                ],
            ], JSON_THROW_ON_ERROR);
            if ($service->completeRegistration($userId, $sessionId, $secondRegistration, $now)) {
                throw new RuntimeException('A concurrent registration must not exceed the five-active-passkey account limit.');
            }
            $activeCount = $pdo->prepare(
                'SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = :user_id AND revoked_at IS NULL'
            );
            $activeCount->execute(['user_id' => $userId]);
            if ((int) $activeCount->fetchColumn() !== 5) {
                throw new RuntimeException('A rejected over-limit registration must not create an additional active credential.');
            }
            foreach ($extraCredentialIds as $extraCredentialId) {
                $pdo->prepare(
                    'DELETE FROM webauthn_credentials WHERE user_id = :user_id AND credential_id_hash = :hash'
                )->execute([
                    'user_id' => $userId,
                    'hash' => hash('sha256', $extraCredentialId),
                ]);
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
