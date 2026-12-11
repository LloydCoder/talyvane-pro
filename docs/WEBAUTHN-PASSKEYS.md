# WebAuthn / Passkey MFA

## Status and activation

The WebAuthn implementation is optional and disabled by default. TOTP remains available as the existing MFA method. Passkeys are a second factor after password authentication; this implementation does not create a passwordless login path.

Composer dependencies are locked in `composer.lock`. The reviewed `web-auth/webauthn-lib` dependency is constrained to the 5.3 patch line beginning at 5.3.18. Run `composer install --no-interaction --prefer-dist`, `composer check-platform-reqs` and `composer audit --locked` in the release build environment, then deploy the resulting `vendor/` directory with the application. Runtime Composer is not required on shared cPanel hosting.

Configure only after the application is served through its final HTTPS origin:

```dotenv
IDENTITY_PUBLIC_ENDPOINTS_ENABLED=true
WEBAUTHN_ENABLED=true
WEBAUTHN_RP_ID=accounts.example.com
APP_URL=https://accounts.example.com
```

`WEBAUTHN_RP_ID` must exactly match the host in `APP_URL`. Parent-domain expansion, wildcard origins, URL paths, query strings, fragments, IP-literal RP IDs and non-canonical default HTTPS ports are rejected. The origin is derived from `APP_URL` and passed to the library as the only allowed origin. Do not enable this feature on a host whose final DNS name, TLS certificate or reverse-proxy origin handling is unsettled.

## Ceremony and account policy

- A user must already have an authenticated auth-level-2 session to register or revoke a passkey. That means a fresh TOTP or already-enrolled passkey MFA step-up is required.
- Registration challenges contain 32 random bytes, expire after five minutes, are stored as SHA-256 digests, and are bound to the user and exact server-side session.
- Registration uses a discoverable/resident credential, requires user verification, requests `attestation: none`, and offers ES256 and RS256.
- The browser response is validated by the maintained WebAuthn library. The stored credential record is bound to the account's opaque UUID user handle and unique credential ID digest.
- After password authentication, the existing MFA challenge can be completed with TOTP/recovery code or an enrolled passkey. A passkey assertion requires user verification and is bound to the exact active MFA challenge.
- MFA challenges and WebAuthn challenges are one-time. Invalid assertions consume their WebAuthn challenge and count against the existing persistent account-wide MFA throttle.
- At most five active passkeys may be registered per account.
- Credential revocation requires auth level 2, invalidates pending WebAuthn ceremonies and revokes all sessions. Accounts with an MFA-required role cannot remove their final active TOTP/passkey factor.
- Credential public keys and authenticator metadata are stored; biometric data, PINs and authenticator private keys are never collected or stored by the application.

## Counter and backup-state handling

Authenticator signature counters are not reliable proof of cloning: some authenticators report zero and synced authenticators or concurrent assertions can produce non-monotonic observations. A non-zero counter regression is recorded as an internal anomaly signal, but it is not treated as proof of cloning and does not automatically lock out the account. The stored counter never moves backwards. The library validates backup eligibility consistency and the application persists backup eligibility/status and user-verification initialization metadata.

## HTTP API

All endpoints are registered only when both identity endpoints and WebAuthn are enabled. Mutating routes require the existing exact-Origin and CSRF protections.

| Method | Path | Purpose |
|---|---|---|
| POST | `/account/mfa/webauthn/options` | Issue passkey MFA assertion options for an active password-login challenge |
| POST | `/account/mfa/webauthn/complete` | Validate the passkey assertion and issue an auth-level-2 session |
| POST | `/account/mfa/webauthn/register/options` | Issue session-bound passkey registration options |
| POST | `/account/mfa/webauthn/register/complete` | Validate and store a passkey credential |
| GET | `/account/mfa/webauthn/credentials` | List the current user's active passkey metadata |
| POST | `/account/mfa/webauthn/revoke` | Revoke an owned credential after step-up authentication |

The native browser helper is `/assets/js/webauthn.js`. It exposes:

- `window.TalyvaneWebAuthn.completeMfaWithPasskey(challengeToken, csrfToken)`
- `window.TalyvaneWebAuthn.registerPasskey(csrfToken)`
- `window.TalyvaneWebAuthn.revokePasskey(credentialId, csrfToken)`

The helper uses same-origin requests, HttpOnly session cookies and the existing CSRF token. It does not persist credential responses in browser storage or log them.

## Deployment verification gates

Before enabling in production:

1. Deploy the exact `composer.lock` dependency graph and the matching `vendor/` tree; run the dependency audit.
2. Apply the WebAuthn schema migration and verify foreign keys and indexes on the target MySQL version.
3. Set the exact HTTPS `APP_URL` and matching `WEBAUTHN_RP_ID`; confirm reverse-proxy headers do not change the browser-visible origin.
4. Verify the browser helper on supported desktop and mobile browsers with at least two authenticator types, including a synced passkey and a hardware security key.
5. Exercise registration, successful MFA, invalid signature, wrong origin, wrong RP ID, expired/replayed challenge, duplicate credential, account suspension, session revocation and final-factor protection.
6. Confirm cPanel PHP version and required extensions (`json`, `openssl`) and test backup/restore of the credential database.

Schedule `php bin/console identity:webauthn:challenges:prune` daily on cPanel. It removes expired or consumed challenge payloads after the 24-hour retention window. Challenge issuance also performs bounded opportunistic cleanup.\n\nKeep `WEBAUTHN_ENABLED=false` until these host-specific checks are complete.
