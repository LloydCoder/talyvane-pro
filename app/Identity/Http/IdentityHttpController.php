<?php

declare(strict_types=1);

namespace Talyvane\Identity\Http;

use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Core\Security\CsrfToken;
use Talyvane\Identity\AccountService;
use Talyvane\Identity\AuthenticationService;
use Talyvane\Identity\Mfa\MfaService;
use Talyvane\Identity\LoginThrottle;
use Talyvane\Identity\Session\SessionCookie;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Identity\WebAuthn\WebAuthnService;

final class IdentityHttpController
{
    private bool $https;

    public function __construct(
        private readonly AccountService $accounts,
        private readonly AuthenticationService $authentication,
        private readonly SessionService $sessions,
        private readonly MfaService $mfa,
        private readonly LoginThrottle $actionThrottle,
        private readonly string $applicationUrl,
        private readonly ?WebAuthnService $webauthn = null,
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    public function register(Router $router): void
    {
        $router->get('/account/csrf', fn (Request $request): Response => $this->issueAnonymousCsrf());
        $router->get('/account/verify-email', fn (Request $request): Response => $this->tokenForm('verify-email', 'Confirm email address'));
        $router->post('/account/verify-email', fn (Request $request): Response => $this->verifyEmail());
        $router->get('/account/reset-password', fn (Request $request): Response => $this->tokenForm('reset-password', 'Choose a new password'));
        $router->post('/account/reset-password', fn (Request $request): Response => $this->resetPassword());
        $router->post('/account/register', fn (Request $request): Response => $this->registerClient());
        $router->post('/account/email-verification/request', fn (Request $request): Response => $this->requestEmailVerification());
        $router->post('/account/password-reset/request', fn (Request $request): Response => $this->requestPasswordReset());
        $router->post('/account/login', fn (Request $request): Response => $this->login());
        $router->post('/account/mfa/complete', fn (Request $request): Response => $this->completeMfa());
        $router->post('/account/mfa/enroll', fn (Request $request): Response => $this->beginMfaEnrollment());
        $router->post('/account/mfa/confirm', fn (Request $request): Response => $this->confirmMfaEnrollment());
        $router->post('/account/logout', fn (Request $request): Response => $this->logout());
        $router->post('/account/session/refresh-csrf', fn (Request $request): Response => $this->refreshSessionCsrf());
        if ($this->webauthn !== null) {
            $router->post('/account/mfa/webauthn/options', fn (Request $request): Response => $this->beginWebAuthnAuthentication());
            $router->post('/account/mfa/webauthn/complete', fn (Request $request): Response => $this->completeWebAuthnAuthentication());
            $router->post('/account/mfa/webauthn/register/options', fn (Request $request): Response => $this->beginWebAuthnRegistration());
            $router->post('/account/mfa/webauthn/register/complete', fn (Request $request): Response => $this->completeWebAuthnRegistration());
            $router->get('/account/mfa/webauthn/credentials', fn (Request $request): Response => $this->listWebAuthnCredentials());
            $router->post('/account/mfa/webauthn/revoke', fn (Request $request): Response => $this->revokeWebAuthnCredential());
        }
    }

    private function issueAnonymousCsrf(): Response
    {
        $token = CsrfToken::generate();
        return $this->json(['csrf_token' => $token], 200, [
            'Set-Cookie' => $this->anonymousCsrfCookie($token),
        ]);
    }

    private function registerClient(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        if (!$this->allowAnonymousAction('registration')) {
            return $this->json(['status' => 'REQUEST_ACCEPTED'], 202);
        }

        $email = $this->postString('email');
        $password = $this->postString('password');
        if ($email === null || $password === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }

        try {
            $this->accounts->registerClient($email, $password);
        } catch (\InvalidArgumentException) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        return $this->json([
            'status' => 'REQUEST_ACCEPTED',
            'message' => 'If the request can be processed, an email with the next step will be sent.',
        ], 202);
    }

    private function requestEmailVerification(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        if (!$this->allowAnonymousAction('email-verification')) {
            return $this->json(['status' => 'REQUEST_ACCEPTED'], 202);
        }

        $email = $this->postString('email');
        if ($email !== null) {
            try {
                $this->accounts->requestEmailVerification($email);
            } catch (\InvalidArgumentException) {
                // Keep the public response indistinguishable for unknown and malformed addresses.
            }
        }

        return $this->json(['status' => 'REQUEST_ACCEPTED'], 202);
    }

    private function requestPasswordReset(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        if (!$this->allowAnonymousAction('password-reset')) {
            return $this->json(['status' => 'REQUEST_ACCEPTED'], 202);
        }

        $email = $this->postString('email');
        if ($email === null) {
            return $this->json(['status' => 'REQUEST_ACCEPTED'], 202);
        }

        try {
            $this->accounts->requestPasswordReset($email);
        } catch (\InvalidArgumentException) {
            // Keep the public response indistinguishable for unknown and malformed addresses.
        }
        return $this->json([
            'status' => 'REQUEST_ACCEPTED',
            'message' => 'If the account is eligible, password-reset instructions will be sent.',
        ], 202);
    }

    private function verifyEmail(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }

        $token = $this->postString('token');
        $verified = $token !== null && $this->accounts->verifyEmail($token);
        return $this->json(['status' => $verified ? 'EMAIL_VERIFIED' : 'LINK_INVALID_OR_EXPIRED'], $verified ? 200 : 400);
    }

    private function resetPassword(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }

        $token = $this->postString('token');
        $password = $this->postString('password');
        if ($token === null || $password === null) {
            return $this->json(['status' => 'LINK_INVALID_OR_EXPIRED'], 400);
        }

        try {
            $reset = $this->accounts->resetPassword($token, $password);
        } catch (\InvalidArgumentException) {
            return $this->json(['status' => 'INVALID_PASSWORD'], 400);
        }
        return $this->json(
            ['status' => $reset ? 'PASSWORD_RESET' : 'LINK_INVALID_OR_EXPIRED'],
            $reset ? 200 : 400,
            $reset ? ['Set-Cookie' => SessionCookie::clear($this->https)] : []
        );
    }

    private function login(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }

        $email = $this->postString('email');
        $password = $this->postString('password');
        if ($email === null || $password === null) {
            return $this->json(['status' => 'AUTHENTICATION_FAILED'], 401);
        }

        try {
            $result = $this->authentication->login(
                $email,
                $password,
                (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
            );
        } catch (\InvalidArgumentException) {
            return $this->json(['status' => 'AUTHENTICATION_FAILED'], 401);
        }

        if ($result->status === 'MFA_REQUIRED') {
            return $this->json([
                'status' => $result->status,
                'challenge_token' => $result->challengeToken,
            ]);
        }

        if ($result->session === null) {
            return $this->json(['status' => 'AUTHENTICATION_FAILED'], 401);
        }

        return $this->json([
            'status' => $result->status,
            'csrf_token' => $result->session->csrfToken,
        ], 200, [
            'Set-Cookie' => SessionCookie::issue($result->session->sessionToken, $this->https),
        ]);
    }

    private function completeMfa(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }

        $challenge = $this->postString('challenge_token');
        $code = $this->postString('code');
        if ($challenge === null || $code === null) {
            return $this->json(['status' => 'AUTHENTICATION_FAILED'], 401);
        }

        $result = $this->authentication->completeMfa($challenge, $code);
        if ($result->session === null) {
            return $this->json(['status' => 'AUTHENTICATION_FAILED'], 401);
        }

        return $this->json([
            'status' => $result->status,
            'csrf_token' => $result->session->csrfToken,
        ], 200, [
            'Set-Cookie' => SessionCookie::issue($result->session->sessionToken, $this->https),
        ]);
    }

    private function beginMfaEnrollment(): Response
    {
        $identity = $this->authenticatedSession();
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }

        $enrollment = $this->mfa->beginTotpEnrollment($identity->userId);
        return $this->json([
            'status' => 'MFA_ENROLLMENT_PENDING',
            'method_id' => $enrollment['method_id'],
            'secret' => $enrollment['secret'],
            'expires_at' => $enrollment['expires_at'],
        ]);
    }

    private function confirmMfaEnrollment(): Response
    {
        $identity = $this->authenticatedSession();
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }

        $methodId = $this->postString('method_id');
        $code = $this->postString('code');
        if ($methodId === null || $code === null) {
            return $this->json(['status' => 'MFA_ENROLLMENT_FAILED'], 400);
        }

        $recoveryCodes = $this->mfa->confirmTotpEnrollment($identity->userId, $methodId, $code);
        if ($recoveryCodes === []) {
            return $this->json(['status' => 'MFA_ENROLLMENT_FAILED'], 400);
        }

        $oldToken = $this->sessionToken();
        $grant = $this->sessions->rotate($oldToken, $identity->userId);
        return $this->json([
            'status' => 'MFA_ENABLED',
            'csrf_token' => $grant->csrfToken,
            'reauthentication_required' => $identity->authLevel < 2,
            'recovery_codes' => $recoveryCodes,
            'recovery_codes_notice' => 'Save these codes securely. They are shown only once.',
        ], 200, [
            'Set-Cookie' => SessionCookie::issue($grant->sessionToken, $this->https),
        ]);
    }

    private function beginWebAuthnRegistration(): Response
    {
        $identity = $this->authenticatedSession();
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($identity->authLevel < 2) {
            return $this->json(['status' => 'STEP_UP_AUTHENTICATION_REQUIRED'], 403);
        }

        try {
            $options = $this->webauthn?->beginRegistration($identity->userId, $identity->sessionId);
        } catch (\RuntimeException) {
            return $this->json(['status' => 'PASSKEY_REGISTRATION_UNAVAILABLE'], 409);
        }
        return $this->json(['status' => 'PASSKEY_REGISTRATION_OPTIONS', 'publicKey' => $options]);
    }

    private function completeWebAuthnRegistration(): Response
    {
        $identity = $this->authenticatedSession();
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($identity->authLevel < 2) {
            return $this->json(['status' => 'STEP_UP_AUTHENTICATION_REQUIRED'], 403);
        }

        $credential = $this->postCredentialJson();
        if ($credential === null) {
            return $this->json(['status' => 'PASSKEY_REGISTRATION_FAILED'], 400);
        }
        $registered = $this->webauthn?->completeRegistration(
            $identity->userId,
            $identity->sessionId,
            $credential
        ) ?? false;
        return $this->json(
            ['status' => $registered ? 'PASSKEY_REGISTERED' : 'PASSKEY_REGISTRATION_FAILED'],
            $registered ? 200 : 400
        );
    }

    private function beginWebAuthnAuthentication(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $challengeToken = $this->postString('challenge_token');
        if ($challengeToken === null) {
            return $this->json(['status' => 'AUTHENTICATION_FAILED'], 401);
        }
        $options = $this->webauthn?->beginAuthentication($challengeToken);
        if ($options === null) {
            return $this->json(['status' => 'MFA_METHOD_UNAVAILABLE'], 404);
        }
        return $this->json(['status' => 'WEBAUTHN_OPTIONS', 'publicKey' => $options]);
    }

    private function completeWebAuthnAuthentication(): Response
    {
        if (!$this->validAnonymousCsrf()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $challengeToken = $this->postString('challenge_token');
        $credential = $this->postCredentialJson();
        if ($challengeToken === null || $credential === null) {
            return $this->json(['status' => 'AUTHENTICATION_FAILED'], 401);
        }

        $grant = $this->webauthn?->completeAuthentication($challengeToken, $credential);
        if ($grant === null) {
            return $this->json(['status' => 'AUTHENTICATION_FAILED'], 401);
        }

        return $this->json([
            'status' => 'AUTHENTICATED',
            'csrf_token' => $grant->csrfToken,
        ], 200, [
            'Set-Cookie' => SessionCookie::issue($grant->sessionToken, $this->https),
        ]);
    }

    private function listWebAuthnCredentials(): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        return $this->json([
            'status' => 'PASSKEY_CREDENTIALS',
            'credentials' => $this->webauthn?->listCredentials($identity->userId) ?? [],
        ]);
    }

    private function revokeWebAuthnCredential(): Response
    {
        $identity = $this->authenticatedSession();
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($identity->authLevel < 2) {
            return $this->json(['status' => 'STEP_UP_AUTHENTICATION_REQUIRED'], 403);
        }
        $credentialId = $this->postString('credential_id');
        if ($credentialId === null) {
            return $this->json(['status' => 'PASSKEY_REVOCATION_FAILED'], 400);
        }
        $revoked = $this->webauthn?->revokeCredential(
            $identity->userId,
            $identity->sessionId,
            $credentialId
        ) ?? false;
        if (!$revoked) {
            return $this->json(['status' => 'PASSKEY_REVOCATION_FAILED'], 409);
        }
        return $this->json(['status' => 'PASSKEY_REVOKED', 'reauthentication_required' => true], 200, [
            'Set-Cookie' => SessionCookie::clear($this->https),
        ]);
    }

    private function refreshSessionCsrf(): Response
    {
        $oldToken = $this->sessionToken();
        $identity = $this->sessions->authenticate($oldToken);
        if ($identity === null || !$this->sameOrigin()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }

        try {
            $grant = $this->sessions->rotate($oldToken, $identity->userId);
        } catch (\RuntimeException) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }

        return $this->json([
            'status' => 'SESSION_REFRESHED',
            'csrf_token' => $grant->csrfToken,
        ], 200, [
            'Set-Cookie' => SessionCookie::issue($grant->sessionToken, $this->https),
        ]);
    }

    private function logout(): Response
    {
        $identity = $this->authenticatedSession();
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }

        $this->authentication->logout($this->sessionToken());
        return $this->json(['status' => 'SIGNED_OUT'], 200, [
            'Set-Cookie' => SessionCookie::clear($this->https),
        ]);
    }

    private function authenticatedSession(): ?\Talyvane\Identity\Session\SessionIdentity
    {
        $token = $this->sessionToken();
        $identity = $this->sessions->authenticate($token);
        if ($identity === null) {
            return null;
        }

        $submitted = $this->postString('_csrf') ?? '';
        if (!$this->sameOrigin() || !$this->sessions->verifyCsrf($token, $submitted)) {
            return null;
        }

        return $identity;
    }

    private function validAnonymousCsrf(): bool
    {
        $name = $this->anonymousCsrfCookieName();
        $cookie = $_COOKIE[$name] ?? '';
        $submitted = $this->postString('_csrf') ?? '';

        return is_string($cookie)
            && $this->sameOrigin()
            && CsrfToken::matches($cookie, $submitted);
    }

    private function sameOrigin(): bool
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $expected = parse_url($this->applicationUrl);
        $actual = parse_url(is_string($origin) ? $origin : '');
        if (!is_array($expected) || !is_array($actual) || !isset($expected['scheme'], $expected['host'], $actual['scheme'], $actual['host'])) {
            return false;
        }

        $expectedPort = $expected['port'] ?? (strtolower($expected['scheme']) === 'https' ? 443 : 80);
        $actualPort = $actual['port'] ?? (strtolower($actual['scheme']) === 'https' ? 443 : 80);

        return strtolower($expected['scheme']) === strtolower($actual['scheme'])
            && strtolower($expected['host']) === strtolower($actual['host'])
            && $expectedPort === $actualPort
            && !isset($actual['user'])
            && !isset($actual['pass']);
    }

    private function tokenForm(string $purpose, string $heading): Response
    {
        $token = $_GET['token'] ?? '';
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1) {
            return Response::html('<!doctype html><html lang="en"><meta charset="utf-8"><title>Link unavailable</title><h1>Link unavailable</h1></html>', 400, [
                'Cache-Control' => 'no-store',
            ]);
        }

        $csrf = CsrfToken::generate();
        $action = '/account/' . $purpose;
        $safeToken = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeAction = htmlspecialchars($action, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeHeading = htmlspecialchars($heading, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $passwordField = $purpose === 'reset-password'
            ? '<label>New password <input type="password" name="password" minlength="15" maxlength="1024" autocomplete="new-password" required></label>'
            : '';

        $html = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $safeHeading . ' — Maison Privé</title><main><h1>' . $safeHeading . '</h1>'
            . '<form method="post" action="' . $safeAction . '">'
            . '<input type="hidden" name="token" value="' . $safeToken . '">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . $passwordField
            . '<button type="submit">Continue</button></form></main></html>';

        return Response::html($html, 200, [
            'Cache-Control' => 'no-store',
            'Set-Cookie' => $this->anonymousCsrfCookie($csrf),
        ]);
    }

    private function allowAnonymousAction(string $action): bool
    {
        $ipAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $bucket = $action . '@identity.talyvane';
        if ($this->actionThrottle->isBlocked($bucket, $ipAddress)) {
            return false;
        }

        $this->actionThrottle->recordFailure($bucket, $ipAddress);
        return true;
    }

    private function anonymousCsrfCookieName(): string
    {
        return $this->https ? '__Host-talyvane-csrf' : 'talyvane_csrf';
    }

    private function anonymousCsrfCookie(string $token): string
    {
        $secure = $this->https ? '; Secure' : '';
        return $this->anonymousCsrfCookieName() . '=' . rawurlencode($token)
            . '; Path=/; HttpOnly; SameSite=Strict' . $secure;
    }

    private function sessionToken(): string
    {
        $token = $_COOKIE[SessionCookie::name($this->https)] ?? '';
        return is_string($token) ? $token : '';
    }

    private function postCredentialJson(): ?string
    {
        $value = $_POST['credential'] ?? null;
        return is_string($value) && $value !== '' && strlen($value) <= 32768 ? $value : null;
    }

    private function postString(string $key): ?string
    {
        $value = $_POST[$key] ?? null;
        return is_string($value) && strlen($value) <= 4096 ? $value : null;
    }

    /** @param array<string, mixed> $payload @param array<string, string> $headers */
    private function json(array $payload, int $status = 200, array $headers = []): Response
    {
        return new Response(
            json_encode($payload, JSON_THROW_ON_ERROR),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'] + $headers
        );
    }
}
