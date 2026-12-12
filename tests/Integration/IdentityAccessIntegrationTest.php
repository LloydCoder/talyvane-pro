<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Admin\Dashboard\AdminDashboardService;
use Talyvane\Identity\AccountService;
use Talyvane\Identity\BootstrapAdminService;
use Talyvane\Identity\AccountLifecycleService;
use Talyvane\Identity\AccountStatus;
use Talyvane\Identity\AuthenticationService;
use Talyvane\Identity\LoginThrottle;
use Talyvane\Identity\MfaAttemptThrottle;
use Talyvane\Identity\SecurityEventRecorder;
use Talyvane\Identity\Authorization\RoleAssignmentService;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\IdentityNotifier;
use Talyvane\Identity\Mfa\MfaService;
use Talyvane\Identity\Mfa\Totp;
use Talyvane\Identity\Security\PasswordHasher;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Identity\Verification\HmacWebhookVerifier;
use Talyvane\Identity\Verification\VerificationService;
use Talyvane\Identity\Verification\VerificationQueueService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'runs account, email token, password recovery, session, MFA, RBAC and verification flows' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();

        $notifier = new class implements IdentityNotifier {
            public array $verificationTokens = [];
            public array $resetTokens = [];
            public function sendEmailVerification(string $email, string $token): void { $this->verificationTokens[] = $token; }
            public function sendPasswordReset(string $email, string $token): void { $this->resetTokens[] = $token; }
        };

        $userId = null;
        $otherUserId = null;
        try {
            $key = bin2hex(random_bytes(32));
            putenv('APP_KEY=' . $key);
            $hasher = new PasswordHasher();
            $sessions = new SessionService($pdo);
            $accounts = new AccountService($pdo, $hasher, $notifier, $sessions);
            try {
                $accounts->registerClient('too-short-' . bin2hex(random_bytes(4)) . '@example.test', 'shortpass1234');
                throw new RuntimeException('Single-factor passwords shorter than 15 characters must be rejected.');
            } catch (InvalidArgumentException) {
                // NIST SP 800-63B-4 single-factor minimum.
            }
            $email = 'phase3-' . bin2hex(random_bytes(6)) . '@example.test';
            $password = 'correct horse battery staple 2026';

            if (!$accounts->registerClient($email, $password)) {
                throw new RuntimeException('A new client account was not registered.');
            }
            $userQuery = $pdo->prepare('SELECT id, status, email_verified_at FROM users WHERE email_normalized = :email');
            $userQuery->execute(['email' => strtolower($email)]);
            $user = $userQuery->fetch();
            if (!is_array($user) || $user['status'] !== 'PENDING_EMAIL' || $user['email_verified_at'] !== null) {
                throw new RuntimeException('New account must remain pending until email ownership is verified.');
            }
            $userId = (string) $user['id'];

            $tokenQuery = $pdo->prepare('SELECT token_hash FROM identity_tokens WHERE user_id = :user_id AND purpose = :purpose');
            $tokenQuery->execute(['user_id' => $userId, 'purpose' => 'EMAIL_VERIFICATION']);
            $storedHash = $tokenQuery->fetchColumn();
            $emailToken = $notifier->verificationTokens[0] ?? '';
            if (!is_string($storedHash) || !hash_equals($storedHash, hash('sha256', $emailToken))) {
                throw new RuntimeException('Only the hash of the email verification token may be stored.');
            }
            if (!$accounts->verifyEmail($emailToken) || $accounts->verifyEmail($emailToken)) {
                throw new RuntimeException('Email verification must be valid once and single-use.');
            }

            $attempt = $accounts->authenticate($email, $password);
            if (!$attempt->authenticated || $attempt->userId !== $userId || $attempt->requiresMfa) {
                throw new RuntimeException('Verified client credentials should authenticate without an MFA requirement.');
            }

            $grant = $sessions->create($userId, now: time());
            $identity = $sessions->authenticate($grant->sessionToken);
            if ($identity === null || $identity->userId !== $userId || !$sessions->verifyCsrf($grant->sessionToken, $grant->csrfToken)) {
                throw new RuntimeException('Session authentication or session-bound CSRF verification failed.');
            }
            $csrfNow = time();
            $csrfTokenOne = $sessions->issueCsrfToken($grant->sessionToken, $csrfNow + 1);
            $csrfTokenTwo = $sessions->issueCsrfToken($grant->sessionToken, $csrfNow + 2);
            if (!is_string($csrfTokenOne) || !is_string($csrfTokenTwo)
                || !$sessions->verifyCsrf($grant->sessionToken, $csrfTokenOne)
                || !$sessions->verifyCsrf($grant->sessionToken, $csrfTokenTwo)
                || !$sessions->verifyCsrf($grant->sessionToken, $grant->csrfToken)) {
                throw new RuntimeException('A session must support multiple short-lived CSRF tokens without invalidating open tabs.');
            }

            $accounts->requestPasswordReset($email);
            $resetToken = $notifier->resetTokens[0] ?? '';
            if ($resetToken === '' || !$accounts->resetPassword($resetToken, 'new secure passphrase 2026')) {
                throw new RuntimeException('Single-use password reset flow failed.');
            }
            if ($sessions->authenticate($grant->sessionToken) !== null || $accounts->resetPassword($resetToken, 'another passphrase 2026')) {
                throw new RuntimeException('Password reset must revoke sessions and consume the reset token.');
            }

            $mfa = new MfaService($pdo, $key, $sessions);
            $otherUserId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
            $otherEmail = 'phase3-other-' . bin2hex(random_bytes(5)) . '@example.test';
            $otherAccount = $pdo->prepare(
                "INSERT INTO users (id, email, email_normalized, password_hash, status, email_verified_at, created_at, updated_at)
                 VALUES (:id, :email, :normalized, :hash, 'ACTIVE', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $otherAccount->execute([
                'id' => $otherUserId,
                'email' => $otherEmail,
                'normalized' => strtolower($otherEmail),
                'hash' => $hasher->hash('another test account passphrase 2026'),
            ]);
            $boundEnrollment = $mfa->beginTotpEnrollment($userId, time() + 10);
            $reassignFactor = $pdo->prepare('UPDATE mfa_methods SET user_id = :other_user_id WHERE id = :method_id');
            $reassignFactor->execute(['other_user_id' => $otherUserId, 'method_id' => $boundEnrollment['method_id']]);
            try {
                $mfa->confirmTotpEnrollment(
                    $otherUserId,
                    $boundEnrollment['method_id'],
                    Totp::codeAt($boundEnrollment['secret'], time() + 10),
                    time() + 10
                );
                throw new RuntimeException('An encrypted TOTP secret must not be transferable between account owners.');
            } catch (RuntimeException $exception) {
                if (!str_contains($exception->getMessage(), 'could not be decrypted')) {
                    throw $exception;
                }
            }
            $enrollment = $mfa->beginTotpEnrollment($userId);
            $now = time();
            $codes = $mfa->confirmTotpEnrollment(
                $userId,
                $enrollment['method_id'],
                Totp::codeAt($enrollment['secret'], $now),
                $now
            );
            if (count($codes) !== 10 || !$mfa->hasActiveMfa($userId)) {
                throw new RuntimeException('TOTP enrollment and recovery code generation failed.');
            }
            $code = Totp::codeAt($enrollment['secret'], $now + 30);
            if (!$mfa->verifyTotp($userId, $code, $now + 30) || $mfa->verifyTotp($userId, $code, $now + 30)) {
                throw new RuntimeException('TOTP must verify once and reject replay.');
            }
            if (!$mfa->consumeRecoveryCode($userId, $codes[0]) || $mfa->consumeRecoveryCode($userId, $codes[0])) {
                throw new RuntimeException('Recovery codes must be single-use.');
            }

            $pendingEnrollment = $mfa->beginTotpEnrollment($userId, $now + 40);
            $correctSetupCode = Totp::codeAt($pendingEnrollment['secret'], $now + 40);
            $wrongSetupCode = str_pad((string) (((int) $correctSetupCode + 1) % 1000000), 6, '0', STR_PAD_LEFT);
            for ($attemptIndex = 0; $attemptIndex < 5; ++$attemptIndex) {
                $mfa->confirmTotpEnrollment($userId, $pendingEnrollment['method_id'], $wrongSetupCode, $now + 40);
            }
            $pendingState = $pdo->prepare('SELECT status FROM mfa_methods WHERE id = :id');
            $pendingState->execute(['id' => $pendingEnrollment['method_id']]);
            if ($pendingState->fetchColumn() !== 'EXPIRED') {
                throw new RuntimeException('MFA enrollment must expire after five incorrect confirmation attempts.');
            }
            $authorization = new AuthorizationService($pdo);
            $verification = new VerificationService($pdo, $authorization, $sessions);
            $caseId = $verification->createCase($otherUserId, 'AGE', 'test-provider');

            $adminIds = [];
            $bootstrap = new BootstrapAdminService($pdo, $hasher);
            $bootstrapEmail = 'phase3-bootstrap-' . bin2hex(random_bytes(5)) . '@example.test';
            $adminIds[] = $bootstrap->bootstrap($bootstrapEmail, 'initial administrator passphrase 2026');
            try {
                $bootstrap->bootstrap('second@example.test', 'second administrator passphrase 2026');
                throw new RuntimeException('Initial administrator bootstrap must be one-time only.');
            } catch (RuntimeException $exception) {
                if (!str_contains($exception->getMessage(), 'already complete')) {
                    throw $exception;
                }
            }

            $secondAdminId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
            $adminIds[] = $secondAdminId;
            $adminEmail = 'phase3-admin-' . bin2hex(random_bytes(5)) . '@example.test';
            $adminInsert = $pdo->prepare(
                "INSERT INTO users (id, email, email_normalized, password_hash, status, email_verified_at, created_at, updated_at)
                 VALUES (:id, :email, :normalized, :hash, 'ACTIVE', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $adminInsert->execute([
                'id' => $secondAdminId,
                'email' => $adminEmail,
                'normalized' => strtolower($adminEmail),
                'hash' => $hasher->hash('second administrator passphrase 2026'),
            ]);
            $adminRole = $pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 SELECT :user_id, id, 'global', NULL FROM roles WHERE role_slug = 'super_admin'"
            );
            $adminRole->execute(['user_id' => $secondAdminId]);
            // A separate third administrator supplies a low-assurance session without
            // rotating either elevated administrator session used for dual approval.
            $thirdAdminId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
            $adminIds[] = $thirdAdminId;
            $thirdAdminEmail = 'phase3-low-aal-admin-' . bin2hex(random_bytes(5)) . '@example.test';
            $adminInsert->execute([
                'id' => $thirdAdminId,
                'email' => $thirdAdminEmail,
                'normalized' => strtolower($thirdAdminEmail),
                'hash' => $hasher->hash('third administrator passphrase 2026'),
            ]);
            $adminRole->execute(['user_id' => $thirdAdminId]);

            $loginFlow = new AuthenticationService(
                $pdo,
                $accounts,
                $sessions,
                $mfa,
                new LoginThrottle($pdo, $key),
                new MfaAttemptThrottle($pdo),
                new SecurityEventRecorder($pdo, $key)
            );

            $expireTransferredFactor = $pdo->prepare("UPDATE mfa_methods SET status = 'EXPIRED' WHERE id = :id");
            $expireTransferredFactor->execute(['id' => $boundEnrollment['method_id']]);
            $otherEnrollment = $mfa->beginTotpEnrollment($otherUserId, $now + 45);
            $otherRecoveryCodes = $mfa->confirmTotpEnrollment(
                $otherUserId,
                $otherEnrollment['method_id'],
                Totp::codeAt($otherEnrollment['secret'], $now + 45),
                $now + 45
            );
            $otherLogin = $loginFlow->login($otherEmail, 'another test account passphrase 2026', '203.0.113.22', null, $now + 60);
            if ($otherLogin->status !== 'MFA_REQUIRED' || $otherLogin->challengeToken === null) {
                throw new RuntimeException('An account with an enrolled optional MFA factor must complete MFA at login.');
            }
            $otherAuthenticated = $loginFlow->completeMfa(
                $otherLogin->challengeToken,
                Totp::codeAt($otherEnrollment['secret'], $now + 90),
                $now + 90
            );
            if ($otherAuthenticated->session === null || count($otherRecoveryCodes) !== 10) {
                throw new RuntimeException('Optional MFA account did not receive a valid elevated session and recovery codes.');
            }
            if (!$mfa->disableTotp($otherAuthenticated->session->sessionToken, $otherEnrollment['method_id'], $now + 95)) {
                throw new RuntimeException('An MFA-authenticated user should be able to remove their optional final factor.');
            }
            if ($mfa->consumeRecoveryCode($otherUserId, $otherRecoveryCodes[0], $now + 96)) {
                throw new RuntimeException('Recovery codes must be invalidated when the final MFA factor is removed.');
            }

            $adminOneEnrollment = $mfa->beginTotpEnrollment($adminIds[0], $now + 45);
            $mfa->confirmTotpEnrollment(
                $adminIds[0],
                $adminOneEnrollment['method_id'],
                Totp::codeAt($adminOneEnrollment['secret'], $now + 45),
                $now + 45
            );
            $adminTwoEnrollment = $mfa->beginTotpEnrollment($adminIds[1], $now + 45);
            $mfa->confirmTotpEnrollment(
                $adminIds[1],
                $adminTwoEnrollment['method_id'],
                Totp::codeAt($adminTwoEnrollment['secret'], $now + 45),
                $now + 45
            );

            $adminOneLogin = $loginFlow->login($bootstrapEmail, 'initial administrator passphrase 2026', '203.0.113.20', null, $now + 60);
            $adminTwoLogin = $loginFlow->login($adminEmail, 'second administrator passphrase 2026', '203.0.113.21', null, $now + 60);
            if ($adminOneLogin->status !== 'MFA_REQUIRED' || $adminOneLogin->challengeToken === null
                || $adminTwoLogin->status !== 'MFA_REQUIRED' || $adminTwoLogin->challengeToken === null) {
                throw new RuntimeException('Both administrators must complete MFA before privileged role approval.');
            }
            $adminOneAuthenticated = $loginFlow->completeMfa(
                $adminOneLogin->challengeToken,
                Totp::codeAt($adminOneEnrollment['secret'], $now + 90),
                $now + 90
            );
            $adminTwoAuthenticated = $loginFlow->completeMfa(
                $adminTwoLogin->challengeToken,
                Totp::codeAt($adminTwoEnrollment['secret'], $now + 90),
                $now + 90
            );
            if ($adminOneAuthenticated->session === null || $adminTwoAuthenticated->session === null) {
                throw new RuntimeException('Both administrators must receive verified MFA sessions.');
            }

            $adminActorSession = $adminOneAuthenticated->session;
            $secondAdminSession = $adminTwoAuthenticated->session;
            $adminLowSession = $sessions->create($adminIds[2], now: $now + 90);
            $roleAssignments = new RoleAssignmentService($pdo, $authorization, $sessions);

            try {
                $roleAssignments->assign($adminLowSession->sessionToken, $userId, 'verification_reviewer', 'case', $caseId, $secondAdminSession->sessionToken, $now + 91);
                throw new RuntimeException('A low-assurance administrator session must not grant a privileged role.');
            } catch (RuntimeException $exception) {
                if (!str_contains($exception->getMessage(), 'permission denied')
                        && !str_contains($exception->getMessage(), 'sufficient assurance')) {
                    throw $exception;
                }
            }

            $globalReviewerMfaRejected = false;
            try {
                $roleAssignments->assign(
                    $adminActorSession->sessionToken,
                    $thirdAdminId,
                    'verification_reviewer',
                    'global',
                    null,
                    $secondAdminSession->sessionToken,
                    $now + 91
                );
            } catch (RuntimeException $exception) {
                if (str_contains($exception->getMessage(), 'Verification reviewers must have an active MFA factor')) {
                    $globalReviewerMfaRejected = true;
                } else {
                    throw $exception;
                }
            }
            if (!$globalReviewerMfaRejected) {
                throw new RuntimeException('A global verification reviewer must have an active MFA factor before role assignment.');
            }

            try {
                $roleAssignments->assign(
                    $adminActorSession->sessionToken,
                    $otherUserId,
                    'verification_reviewer',
                    'case',
                    $caseId,
                    $secondAdminSession->sessionToken,
                    $now + 92
                );
                throw new RuntimeException('A verification case owner must not receive reviewer access to their own case.');
            } catch (RuntimeException $exception) {
                if (!str_contains($exception->getMessage(), 'case owner')) {
                    throw $exception;
                }
            }
            $roleAssignments->assign($adminActorSession->sessionToken, $userId, 'verification_reviewer', 'case', $caseId, $secondAdminSession->sessionToken, $now + 92);

            $verificationQueue = new VerificationQueueService($pdo, $sessions, $authorization);
            $pdo->prepare(
                "UPDATE mfa_methods SET status = 'REVOKED' WHERE user_id = :user_id AND status = 'ACTIVE'"
            )->execute(['user_id' => $userId]);
            $passkeyRecordId = sprintf(
                '%s-%s-%s-%s-%s',
                bin2hex(random_bytes(4)),
                bin2hex(random_bytes(2)),
                bin2hex(random_bytes(2)),
                bin2hex(random_bytes(2)),
                bin2hex(random_bytes(6))
            );
            $pdo->prepare(
                'INSERT INTO webauthn_credentials
                 (id, user_id, credential_id_hash, credential_record_json, sign_count, created_at)
                 VALUES (:id, :user_id, :credential_hash, :record, 0, UTC_TIMESTAMP())'
            )->execute([
                'id' => $passkeyRecordId,
                'user_id' => $userId,
                'credential_hash' => hash('sha256', random_bytes(32)),
                'record' => '{}',
            ]);
            if (!$mfa->hasActiveMfa($userId)) {
                throw new RuntimeException('A passkey-only reviewer must count as MFA-enrolled.');
            }
            $assignmentRequest = $verificationQueue->requestAssignment(
                $adminActorSession->sessionToken,
                $caseId,
                $userId,
                $now + 93
            );
            if ($assignmentRequest === null) {
                throw new RuntimeException('A privileged administrator should be able to request reviewer assignment.');
            }
            if ($verificationQueue->approveAssignment($adminActorSession->sessionToken, $assignmentRequest, $now + 94)) {
                throw new RuntimeException('The requesting administrator must not approve their own reviewer assignment.');
            }
            if (!$verificationQueue->approveAssignment($secondAdminSession->sessionToken, $assignmentRequest, $now + 95)) {
                throw new RuntimeException('A distinct privileged administrator should approve the reviewer assignment.');
            }
            $pdo->prepare("UPDATE mfa_methods SET status = 'ACTIVE' WHERE id = :id")
                ->execute(['id' => $enrollment['method_id']]);
            $pdo->prepare('UPDATE webauthn_credentials SET revoked_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute(['id' => $passkeyRecordId]);
            $assignedReviewer = $pdo->prepare('SELECT assigned_reviewer_id FROM verification_cases WHERE id=:id');
            $assignedReviewer->execute(['id' => $caseId]);
            if ($assignedReviewer->fetchColumn() !== $userId) {
                throw new RuntimeException('The dual-approved reviewer must be bound to the verification case.');
            }

            try {
                $roleAssignments->assign($adminActorSession->sessionToken, $userId, 'super_admin', 'global', null, null, $now + 96);
                throw new RuntimeException('A high-impact role must require independent second approval.');
            } catch (RuntimeException $exception) {
                if (!str_contains($exception->getMessage(), 'second approver')) {
                    throw $exception;
                }
            }
            // MFA failure budgets persist across newly issued challenges for the same account.
            for ($failureIndex = 0; $failureIndex < 5; ++$failureIndex) {
                $freshChallenge = $loginFlow->login(
                    $bootstrapEmail,
                    'initial administrator passphrase 2026',
                    '203.0.113.20',
                    null,
                    $now + 100 + $failureIndex
                );
                if ($freshChallenge->status !== 'MFA_REQUIRED' || $freshChallenge->challengeToken === null) {
                    throw new RuntimeException('A fresh MFA challenge should be issued before the account-wide failure budget is exhausted.');
                }
                $rejected = $loginFlow->completeMfa($freshChallenge->challengeToken, 'not-a-valid-code', $now + 110 + $failureIndex);
                if ($rejected->status !== 'DENIED') {
                    throw new RuntimeException('An invalid MFA response must be denied.');
                }
            }
            $blockedLogin = $loginFlow->login(
                $bootstrapEmail,
                'initial administrator passphrase 2026',
                '203.0.113.20',
                null,
                $now + 120
            );
            if ($blockedLogin->status !== 'DENIED' || $blockedLogin->challengeToken !== null) {
                throw new RuntimeException('Repeated MFA failures across separate challenges must block further MFA challenge issuance.');
            }

            $login = $loginFlow->login($email, 'new secure passphrase 2026', '203.0.113.10', null, $now + 60);
            if ($login->status !== 'MFA_REQUIRED' || $login->challengeToken === null) {
                throw new RuntimeException('An enrolled MFA factor must require a separate login challenge.');
            }
            $completed = $loginFlow->completeMfa(
                $login->challengeToken,
                Totp::codeAt($enrollment['secret'], $now + 90),
                $now + 90
            );
            if ($completed->status !== 'AUTHENTICATED' || $completed->session === null) {
                throw new RuntimeException('A valid second factor must complete authentication.');
            }
            $authenticatedSession = $sessions->authenticate($completed->session->sessionToken, $now + 90);
            if ($authenticatedSession === null || $authenticatedSession->authLevel !== 2) {
                throw new RuntimeException('Successful MFA must issue an AAL2-style application session.');
            }
            $rotatedSession = $sessions->rotate($completed->session->sessionToken, $userId, now: $now + 95);
            if ($rotatedSession->expiresAt !== $completed->session->expiresAt) {
                throw new RuntimeException('Session rotation must preserve the original absolute expiry and must not extend the session lifetime.');
            }
            $rotatedIdentity = $sessions->authenticate($rotatedSession->sessionToken, $now + 96);
            if ($rotatedIdentity === null || $rotatedIdentity->authLevel !== 2) {
                throw new RuntimeException('Session rotation must preserve the verified MFA assurance level.');
            }
            $wrongOwnerRejected = false;
            try {
                $sessions->rotate($rotatedSession->sessionToken, 'not-the-session-owner', now: $now + 96);
            } catch (RuntimeException) {
                $wrongOwnerRejected = true;
            }
            if (!$wrongOwnerRejected) {
                throw new RuntimeException('A user must not rotate another account’s session.');
            }
            $oldAfterRotation = $sessions->authenticate($completed->session->sessionToken, $now + 96);
            if ($oldAfterRotation !== null) {
                throw new RuntimeException('Session rotation must revoke the old token.');
            }
            $newAfterRotation = $sessions->authenticate($rotatedSession->sessionToken, $now + 96);
            if ($newAfterRotation === null) {
                throw new RuntimeException('Session rotation must issue a live replacement token.');
            }
            $reviewQueue = $verificationQueue->queue($rotatedSession->sessionToken, now: $now + 97);
            if ($reviewQueue === null || count($reviewQueue['items']) !== 1 || $reviewQueue['items'][0]['case_id'] !== $caseId) {
                throw new RuntimeException('A case-scoped reviewer should only see their assigned verification case.');
            }

            $selfCaseId = $verification->createCase($userId, 'IDENTITY', 'test-provider');
            $reviewerRole = $pdo->prepare("SELECT id FROM roles WHERE role_slug='verification_reviewer' LIMIT 1");
            $reviewerRole->execute();
            $reviewerRoleId = $reviewerRole->fetchColumn();
            if (!is_string($reviewerRoleId) && !is_int($reviewerRoleId)) {
                throw new RuntimeException('The verification reviewer role fixture is unavailable.');
            }
            $pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 VALUES (:user_id, :role_id, 'global', NULL)"
            )->execute(['user_id' => $userId, 'role_id' => (int) $reviewerRoleId]);
            if ($verification->recordManualDecision(
                $selfCaseId,
                $rotatedSession->sessionToken,
                'FAILED',
                'SELF_REVIEW_BLOCKED',
                null,
                $now + 97
            )) {
                throw new RuntimeException('A global reviewer must not decide their own verification case.');
            }
            $selfQueue = $verificationQueue->queue($rotatedSession->sessionToken, now: $now + 97);
            if ($selfQueue !== null && array_filter(
                $selfQueue['items'],
                static fn (array $item): bool => $item['case_id'] === $selfCaseId
            ) !== []) {
                throw new RuntimeException('A reviewer must not see their own case as a reviewable queue item.');
            }
            $pdo->prepare(
                "DELETE FROM user_roles WHERE user_id = :user_id AND role_id = :role_id
                 AND scope_type = 'global' AND scope_id IS NULL"
            )->execute(['user_id' => $userId, 'role_id' => (int) $reviewerRoleId]);

            $clientLowSession = $sessions->create($userId, now: $now + 96);
            $lowIdentity = $sessions->authenticate($clientLowSession->sessionToken, $now + 97);
            if ($lowIdentity === null || $lowIdentity->authLevel !== 1) {
                throw new RuntimeException('Low-assurance session fixture did not authenticate at auth level 1.');
            }
            $lowQueue = $verificationQueue->queue($clientLowSession->sessionToken, now: $now + 97);
            if ($lowQueue !== null && $lowQueue['items'] !== []) {
                throw new RuntimeException('A low-assurance session must not read a verification review queue.');
            }            $otherCase = $verification->createCase($otherUserId, 'IDENTITY', 'test-provider');
            if ($verification->recordManualDecision($otherCase, $rotatedSession->sessionToken, 'FAILED', 'CROSS_CASE_ATTEMPT', null, $now + 97)) {
                throw new RuntimeException('A case-scoped reviewer must not decide another account verification case.');
            }
            if ($authorization->allows($userId, 'verification.review', ['case_id' => $caseId], 1)) {
                throw new RuntimeException('MFA-required verification permission was granted to auth level 1.');
            }
            $expires = gmdate('Y-m-d H:i:s', $now + 3600);
            if ($verification->recordManualDecision($caseId, $clientLowSession->sessionToken, 'PASSED', 'MANUAL_REVIEW_OK', $expires, $now + 97)) {
                throw new RuntimeException('A verification reviewer without MFA must not make a manual decision.');
            }
            if (!$verification->recordManualDecision($caseId, $rotatedSession->sessionToken, 'PASSED', 'MANUAL_REVIEW_OK', $expires, $now + 98)) {
                throw new RuntimeException('An MFA-authenticated verification reviewer should be able to complete a case.');
            }
            $closedQueue = $verificationQueue->queue($rotatedSession->sessionToken, now: $now + 99);
            if ($closedQueue === null || $closedQueue['items'] !== []) {
                throw new RuntimeException('A completed verification case must leave the active reviewer queue.');
            }
            if ($mfa->disableTotp($clientLowSession->sessionToken, $enrollment['method_id'], $now + 99)) {
                throw new RuntimeException('A low-assurance session must not remove an MFA factor.');
            }
            if (!$verification->hasCurrentAgePass($otherUserId)) {
                throw new RuntimeException('A current passed age-assurance result should satisfy the policy.');
            }

            $rateLimit = new LoginThrottle($pdo, $key, 2, 900, 300);
            $rateLimit->recordFailure('unknown@example.test', '203.0.113.11', $now);
            if ($rateLimit->isBlocked('unknown@example.test', '203.0.113.11', $now + 1)) {
                throw new RuntimeException('Login throttle blocked before the configured attempt threshold.');
            }
            $rateLimit->recordFailure('unknown@example.test', '203.0.113.11', $now + 1);
            if (!$rateLimit->isBlocked('unknown@example.test', '203.0.113.11', $now + 2)) {
                throw new RuntimeException('Login throttle did not block after the configured attempt threshold.');
            }
            $rateLimit->clear('unknown@example.test', '203.0.113.11');

            $lifecycle = new AccountLifecycleService($pdo, $sessions, $authorization);
            if ($lifecycle->transition($adminLowSession->sessionToken, $userId, AccountStatus::SUSPENDED, 'SAFETY_REVIEW', $now + 100)) {
                throw new RuntimeException('A low-assurance administrator session must not change account status.');
            }
            if (!$lifecycle->transition($adminActorSession->sessionToken, $userId, AccountStatus::SUSPENDED, 'SAFETY_REVIEW', $now + 100)) {
                throw new RuntimeException('An MFA-authenticated security administrator should be able to suspend an account.');
            }
            if ($sessions->authenticate($rotatedSession->sessionToken, $now + 101) !== null) {
                throw new RuntimeException('Account suspension must revoke all active sessions.');
            }
            if (!$lifecycle->transition($adminActorSession->sessionToken, $userId, AccountStatus::ACTIVE, 'REVIEW_CLEARED', $now + 102)
                || $lifecycle->transition($adminActorSession->sessionToken, $userId, AccountStatus::PENDING_EMAIL, 'INVALID_TRANSITION', $now + 103)) {
                throw new RuntimeException('Account lifecycle transition validation failed.');
            }

            $providerCase = $verification->createCase($userId, 'AGE', 'test-provider');
            $reviewerRole = $pdo->prepare("SELECT id FROM roles WHERE role_slug='verification_reviewer'");
            $reviewerRole->execute();
            $reviewerRoleId = $reviewerRole->fetchColumn();
            if (!is_string($reviewerRoleId) && !is_int($reviewerRoleId)) {
                throw new RuntimeException('Verification reviewer role must exist for webhook assignment cleanup coverage.');
            }
            $pdo->prepare('UPDATE verification_cases SET assigned_reviewer_id=:reviewer WHERE id=:case')
                ->execute(['reviewer' => $userId, 'case' => $providerCase]);
            $pdo->prepare("INSERT INTO user_roles (user_id, role_id, scope_type, scope_id) VALUES (:user, :role, 'case', :case)")
                ->execute(['user' => $userId, 'role' => $reviewerRoleId, 'case' => $providerCase]);
            $eventId = 'evt_' . bin2hex(random_bytes(8));
            $timestamp = time();
            $secret = str_repeat('x', 32);
            $body = json_encode([
                'case_id' => $providerCase,
                'provider' => 'test-provider',
                'event_id' => $eventId,
                'status' => 'PASSED',
                'assurance_level' => 'AGE_18_PLUS',
                'expires_at' => $expires,
            ], JSON_THROW_ON_ERROR);
            $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
            $signatureHeader = 't=' . $timestamp . ',v1=' . $signature;
            if (!HmacWebhookVerifier::verify($body, $signatureHeader, $secret, $timestamp)) {
                throw new RuntimeException('Provider webhook signature should verify.');
            }
            if (!$verification->applyProviderWebhook(
                $providerCase,
                'test-provider',
                $body,
                $signatureHeader,
                $secret,
                $timestamp
            )) {
                throw new RuntimeException('A verified, unexpired provider result was not applied.');
            }
            if (!$verification->hasCurrentAgePass($userId)) {
                throw new RuntimeException('A current passed age-assurance result should satisfy the policy.');
            }
            $reviewerGrant = $pdo->prepare("SELECT COUNT(*) FROM user_roles WHERE user_id=:user AND role_id=:role AND scope_type='case' AND scope_id=:case");
            $reviewerGrant->execute(['user' => $userId, 'role' => $reviewerRoleId, 'case' => $providerCase]);
            if ((int) $reviewerGrant->fetchColumn() !== 0) {
                throw new RuntimeException('A provider-finalized verification case must revoke its scoped reviewer role.');
            }
            if ($verification->applyProviderWebhook(
                $providerCase,
                'test-provider',
                $body,
                $signatureHeader,
                $secret,
                $timestamp
            )) {
                throw new RuntimeException('Provider webhook replay must be rejected.');
            }

            $adminDashboard = new AdminDashboardService($pdo, $sessions, $authorization);
            $overview = $adminDashboard->overview($adminActorSession->sessionToken, $now + 200);
            if (!is_array($overview)
                || !isset($overview['account_statuses'], $overview['verification_statuses'])
                || !array_key_exists('security_events_24h', $overview)
                || !array_key_exists('active_sessions', $overview)) {
                throw new RuntimeException('A global MFA-authenticated administrator should receive aggregate dashboard metrics.');
            }
            if ($adminDashboard->overview($adminLowSession->sessionToken, $now + 200) !== null) {
                throw new RuntimeException('A low-assurance administrator must not access the admin dashboard.');
            }
            $ordinaryClientSession = $sessions->create($userId, now: $now + 200);
            if ($adminDashboard->overview($ordinaryClientSession->sessionToken, $now + 200) !== null) {
                throw new RuntimeException('An ordinary client must not access the admin dashboard.');
            }
        } finally {
            putenv('APP_KEY');
            $migrationDirectory = dirname(__DIR__, 2) . '/database/migrations/';
            // Reverse dependent migrations before deleting users or profiles referenced by foreign keys.
            // Phase 8 private financial and locale tables must be removed before their referenced domains.
            $privateGlobalisationMigration = require $migrationDirectory . '20261212100000_add_private_globalisation_financial_primitives.php';
            $privateGlobalisationMigration->down($pdo);
            $localeDisplayNamesMigration = require $migrationDirectory . '20261212100000_create_reference_locale_display_names.php';
            $localeDisplayNamesMigration->down($pdo);
            $currencyLifecycleMigration = require $migrationDirectory . '20261212110000_extend_currency_lifecycle_metadata.php';
            $currencyLifecycleMigration->down($pdo);
            $paymentCoordinationMigration = require $migrationDirectory . '20261211060000_create_payment_coordination.php';
            $paymentCoordinationMigration->down($pdo);
            // Phase 7 payment tables reference booking_requests and users, so remove them first.
            $csrfTokenMigration = require $migrationDirectory . '20261210290000_create_session_csrf_tokens.php';
            $csrfTokenMigration->down($pdo);
            $outboxDeadLetterMigration = require $migrationDirectory . '20261210280000_add_booking_outbox_dead_letter_metadata.php';
            $outboxDeadLetterMigration->down($pdo);
            $privateRetentionMigration = require $migrationDirectory . '20261210270000_add_booking_private_retention_controls.php';
            $privateRetentionMigration->down($pdo);
            $completionReviewMigration = require $migrationDirectory . '20261210250000_create_booking_completion_reviews.php';
            $completionReviewMigration->down($pdo);
            $outboxLeaseMigration = require $migrationDirectory . '20261210200000_add_booking_outbox_claim_leases.php';
            $outboxLeaseMigration->down($pdo);
            $bookingOfferMigration = require $migrationDirectory . '20261210230000_create_booking_offers.php';
            $bookingOfferMigration->down($pdo);
            $bookingPermissionMigration = require $migrationDirectory . '20261210220000_add_booking_manage_permission.php';
            $bookingPermissionMigration->down($pdo);
            $activityConsentMigration = require $migrationDirectory . '20261210190000_create_booking_activity_consent_events.php';
            $activityConsentMigration->down($pdo);
            $privacyHoldMigration = require $migrationDirectory . '20261210310000_create_booking_privacy_hold_events.php';
            $privacyHoldMigration->down($pdo);
            $currencyLifecycleMigration = require $migrationDirectory . '20261212110000_extend_currency_lifecycle_metadata.php';
            $currencyLifecycleMigration->down($pdo);
            $localeDisplayNamesMigration = require $migrationDirectory . '20261212100000_create_reference_locale_display_names.php';
            $localeDisplayNamesMigration->down($pdo);
            $privateGlobalisationMigration = require $migrationDirectory . '20261212100000_add_private_globalisation_financial_primitives.php';
            $privateGlobalisationMigration->down($pdo);

            $bookingMigration = require $migrationDirectory . '20261210160000_create_private_booking_domain.php';
            $bookingMigration->down($pdo);
            $verificationOperationsMigration = require $migrationDirectory . '20261210140000_verification_operations.php';
            $verificationOperationsMigration->down($pdo);
            $profileMigration = require $migrationDirectory . '20261210130000_create_companion_profile_domain.php';
            $profileMigration->down($pdo);

            // Remove reference-data permissions before the identity schema is reset.
            $referencePermissionsMigration = require $migrationDirectory . '20261211150000_add_reference_data_permissions.php';
            $referencePermissionsMigration->down($pdo);

            // Phase 8 permission rows depend on the identity schema; remove them before identity teardown.
            $jurisdictionPermissionsMigration = require $migrationDirectory . '20261211130000_add_jurisdiction_policy_permissions.php';
            $jurisdictionPermissionsMigration->down($pdo);

            // Reference metadata has foreign keys to country reference rows; remove it first.
            $referenceDataMigration = require $migrationDirectory . '20261211140000_create_reference_dataset_imports.php';
            $referenceDataMigration->down($pdo);

            // Phase 8 policy tables hold RESTRICT foreign keys to users; remove them before user fixtures.
            $jurisdictionMigration = require $migrationDirectory . '20261211120000_create_jurisdiction_policy_registry.php';
            $jurisdictionMigration->down($pdo);

            if (is_string($otherUserId)) {
                $deleteOther = $pdo->prepare('DELETE FROM users WHERE id = :id');
                $deleteOther->execute(['id' => $otherUserId]);
            }
            if (is_string($userId)) {
                $delete = $pdo->prepare('DELETE FROM users WHERE id = :id');
                $delete->execute(['id' => $userId]);
            }
            if (isset($adminIds) && is_array($adminIds)) {
                $deleteAdmins = $pdo->prepare('DELETE FROM users WHERE id = :id');
                foreach ($adminIds as $adminId) {
                    $deleteAdmins->execute(['id' => $adminId]);
                }
            }
            $webauthnMigration = require $migrationDirectory . '20261211080000_create_webauthn_credentials.php';
            $webauthnMigration->down($pdo);
            $identityMigration = require $migrationDirectory . '20261210110000_create_identity_access_schema.php';
            $identityMigration->down($pdo);
            $removeLedger = $pdo->prepare('DELETE FROM app_migrations WHERE migration = :migration');
            foreach ([
                '20261212110000_extend_currency_lifecycle_metadata',
                '20261212100000_create_reference_locale_display_names',
                '20261212100000_add_private_globalisation_financial_primitives',
                '20261212110000_extend_currency_lifecycle_metadata',
                '20261212100000_create_reference_locale_display_names',
                '20261212100000_add_private_globalisation_financial_primitives',
                '20261211150000_add_reference_data_permissions',
                '20261211140000_create_reference_dataset_imports',
                '20261211130000_add_jurisdiction_policy_permissions',
                '20261211120000_create_jurisdiction_policy_registry',
                '20261211080000_create_webauthn_credentials',
                '20261211060000_create_payment_coordination',
                '20261210290000_create_session_csrf_tokens',
                '20261210280000_add_booking_outbox_dead_letter_metadata',
                '20261210270000_add_booking_private_retention_controls',
                '20261210250000_create_booking_completion_reviews',
                '20261210230000_create_booking_offers',
                '20261210200000_add_booking_outbox_claim_leases',
                '20261210220000_add_booking_manage_permission',
                '20261210310000_create_booking_privacy_hold_events',
                '20261210190000_create_booking_activity_consent_events',
                '20261210160000_create_private_booking_domain',
                '20261210140000_verification_operations',
                '20261210130000_create_companion_profile_domain',
                '20261210110000_create_identity_access_schema',
            ] as $migrationName) {
                $removeLedger->execute(['migration' => $migrationName]);
            }
        }
    },
];