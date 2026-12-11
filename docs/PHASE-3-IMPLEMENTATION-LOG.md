# Phase 3 Implementation Log

## Status

The original Phase 3 identity/access implementation merged in PR #5; kickoff architecture and initial credential/CSRF primitives merged in PR #4. The deferred passkey and cross-phase authorization closure merged from PR #27 as `c86c2370616675a3e4891a3130f30f0645bca458`. The final PR head `2862617701131e831c8dda00f6cbc8f05c8e8c50` passed PHP CI run #48753985447 on PHP 8.5 and PHP 8.6 and Security Analysis run #48753985443. The passkey HTTP/DB tests were added on code/test head `7ed200ff2016efa215d84e4c1144123bfaca31d1` and passed in PHP CI run #48753760594; Security Analysis run #48753760606 passed on that code/test head. Post-merge main CI run #48754199113 passed both PHP runtimes, and post-merge Security Analysis run #48754199176 passed Semgrep and full-history secret scanning. Phase 3 code implementation is complete and merged. Actual cPanel host, legal, privacy, provider and operational release gates remain external.

## Implemented code

### Account lifecycle
- Argon2id password hashing and rehash support (OWASP minimum 19 MiB / 2 iterations / 1 lane).
- 15-character minimum for client passwords used as a single factor; 16-character initial-administrator minimum; 1,024-byte upper bound, Unicode-aware counting, no composition rules and a small local common-password blocklist. A comprehensive compromised-password corpus remains a hardening item.
- Client registration creates a PENDING_EMAIL account; active access is denied until email ownership is verified.
- Email verification and password-reset tokens are 256-bit random values; only SHA-256 digests are stored.
- Email verification expires after 24 hours; password reset expires after 30 minutes. Both are single-use.
- Password reset consumes outstanding reset tokens and revokes all sessions.
- Account state transitions are explicit; suspension/disablement revokes sessions and outstanding identity tokens.
- Login throttling uses an HMAC fingerprint of normalized email and IP, not raw email/IP values.
- The public reset and verification-resend responses do not disclose whether an account exists.
- Initial super-admin creation is one-time and CLI-only; subsequent high-impact role grants require two independent administrators.

### Sessions and MFA
- Opaque 256-bit session token, digest-only persistence, server-side revocation.
- HTTPS uses a host-only __Host-talyvane cookie with Secure, HttpOnly, SameSite=Lax and Path=/; no Domain attribute.
- Authenticated mutations use a session-bound CSRF token. Pre-authentication mutations use an HttpOnly double-submit cookie, a hidden/API token and exact Origin validation.
- Idle timeout is 30 minutes; absolute timeout is eight hours. Session rotation requires a live matching session.
- TOTP uses RFC 6238; secrets are encrypted with AES-256-GCM using a domain-separated HKDF key and authenticated associated data bound to the user and factor IDs; ciphertext is versioned.
- Enrollment expires after 15 minutes and locks after five invalid confirmation attempts.
- TOTP steps cannot be replayed. Ten recovery codes are generated once, stored as hashes and consumed once.
- MFA challenge lifetime is five minutes, with five attempts. A separate account-wide database throttle persists invalid MFA responses across newly issued challenges: five failures in a 15-minute window block further challenges for 15 minutes; successful MFA clears the budget. A successful challenge creates a short-lived, one-use database proof; only that proof can issue an auth-level-2 session. Session rotation preserves the existing assurance level and cannot elevate it. Required-MFA roles cannot remove their final active factor.
- Successful MFA rotates the session and upgrades the application auth level to 2.

### Authorization and verification
- Explicit roles and permission catalogue; global, own, agency and case scopes.
- Deny-by-default policy; wildcard permissions are rejected.
- Permissions marked MFA-required are denied below auth level 2.
- High-impact role assignment requires two independently authenticated MFA sessions and is written to the security audit table.
- Verification decisions, role assignments, MFA-factor removal and account status changes derive user identity and assurance from live server-side session records rather than caller-supplied user IDs or assurance levels.
- Age eligibility requires a passed, unexpired result. Missing, failed, pending, malformed, expired or revoked states fail closed.
- Provider callbacks are signature-verified inside the service, bound to provider and case identifiers, time-limited and replay-protected.
- Raw identity documents, selfie images and biometric templates are not persisted by this implementation. Only minimal status, assurance, expiry and event metadata are retained.
- Verification decisions are auditable; reviewer access is scoped to assigned cases and requires MFA.

### HTTP integration
- Identity endpoints are registered only when IDENTITY_PUBLIC_ENDPOINTS_ENABLED=true.
- The default in .env.example is false.
- Registration, verification, password recovery, login, MFA challenge/enrolment and logout endpoints are implemented.
- Production identity endpoints require an HTTPS APP_URL.
- Native PHP mail transport is provided as a minimal cPanel adapter; production delivery still requires host mail configuration and SPF/DKIM/DMARC validation.

## TDD and validation

- Acceptance tests were committed before implementation; the initial red run failed because the Phase 3 classes did not exist.
- Unit tests cover lifecycle transitions, deny-by-default and scoped authorization, TOTP RFC vectors/replay, session policy/cookies, verification fail-closed behavior, webhook signatures and email-link safety.
- MySQL integration tests cover account registration, token digest storage, email verification, password reset, session revocation, MFA challenge/replay/recovery and cross-challenge account-wide MFA throttling, login throttling, dual-control role assignment, age verification, webhook replay, account suspension and migration rollback/reapply.
- The original candidate passed PHP 8.5.13 and PHP 8.6.0 with 68 tests per runtime, MySQL 8.4, lint, preflight, DB connectivity, route/asset smoke tests, Semgrep and Gitleaks.
- A subsequent forensic review identified and fixed a cross-challenge MFA brute-force weakness. A regression test exercises five separate challenges; the HTTP runtime is wired to the same persistent throttle service.
- The MFA throttle regression fix passed the revised PHP 8.5/8.6 and security workflows. A subsequent forensic review also fixed the provider-webhook reviewer-revocation path: the locked verification case now supplies `assigned_reviewer_id` (rather than an undefined local), with integration coverage that confirms scoped reviewer access is revoked after provider finalization.
- These results validate GitHub CI only, not the selected shared-cPanel host. The host, mail, TLS, Argon2id load, backup/restore and legal gates remain external.

## Passkey MFA and cross-phase authorization closure

- Composer-managed `web-auth/webauthn-lib` 5.3.18 is locked in `composer.lock`; the resolved transitive packages are MIT-licensed and the exact lock is audited in CI.
- Registration and assertion ceremonies use the pure-PHP library. The relying party is restricted to one exact HTTPS origin and exact RP ID; required user verification, resident credentials, `attestation: none`, challenge entropy, five-minute expiry, purpose/account/session binding, one-time consumption and credential ownership checks are enforced.
- Passkeys are an additional second factor after password authentication, not a passwordless login path. Existing TOTP and recovery codes remain supported. Passkey registration and revocation require a fresh auth-level-2 session; account MFA throttling, final-factor protection and session revocation are enforced.
- Counter regressions are risk signals, not proof of cloning; the stored counter remains monotonic. Backup eligibility/status and UV initialization metadata are persisted.
- MySQL integration coverage includes registration/authentication, replay/expiry, wrong origin/RP ID, invalid signatures, wrong user handle, credential substitution, missing UV, cross-origin attempts, suspension, duplicate/over-limit credentials, revocation and challenge retention. HTTP integration coverage also verifies authenticated registration options require a valid session CSRF token and same origin, invalid CSRF cannot revoke a credential, and anonymous MFA options require anonymous CSRF.
- PR #27 also closes the identified authorization gaps across booking participants, concierge operations, profile/media reviewers, verification reviewers and private payment coordination. The exact-head integration suite passes on PHP 8.5 and 8.6.
- `WEBAUTHN_ENABLED=false` remains the default. The shared-host deployment must install the exact lockfile and deploy its matching `vendor/` tree; Composer is not required at runtime. A real cPanel PHP-extension/origin/browser/backup-restore test remains an external deployment gate.
- No age/identity provider is selected or contracted. The provider boundary is implemented; provider-specific onboarding, DPIA, data transfer review and production credentials are not.
- The actual cPanel host is not connected to this workflow. Argon2id performance, PHP handler, mail delivery, TLS, cookie behavior, database version, storage permissions and backup/restore must be tested there.
- The CLI bootstrap command requires APP_BOOTSTRAP_ADMIN_EMAIL and APP_BOOTSTRAP_ADMIN_PASSWORD to be injected into the one-time CLI process environment. Do not place the bootstrap password in a committed file or persistent .env.
- DELETION_PENDING is supported; irreversible erasure is intentionally reserved for the Phase 10 privacy/retention workflow so legal holds and dependent records are not destroyed prematurely.
- Production registration remains disabled until legal, privacy, host and provider gates are signed off.
