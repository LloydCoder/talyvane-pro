# Phase 3 — Identity and Access Implementation Plan

## Phase objective

Deliver a complete, testable identity and access foundation before exposing companion onboarding, client portals, concierge operations or admin capabilities.

## Engineering workstreams

### 3.0 — Architecture and threat model
- [x] Separate account identity, authentication, age assurance, identity proofing, profile ownership and media-publication consent.
- [x] Define account and verification state machines.
- [x] Define role/scope matrix and restricted-evidence boundary.
- [x] Research current NIST, OWASP, PHP, W3C, ICO and Ofcom sources.
- [ ] Confirm target operating entity and launch jurisdictions before provider procurement.

### 3.1 — Credential and CSRF primitives
- [x] Argon2id password hashing with runtime capability checks and rehash support.
- [x] Cryptographically random CSRF tokens with constant-time verification.
- [x] Password and CSRF primitive tests.
- [x] Password policy: 15-character minimum for client single-factor passwords; 16-character minimum for initial administrator; 1,024-byte upper bound; no composition rules; Unicode-aware validation and a local common-password blocklist.
- [ ] Integrate and maintain a broader breached/common-password blocklist before production.
- [ ] Benchmark Argon2id latency and memory pressure on the selected cPanel host.

### 3.2 — Account lifecycle and email ownership
- [x] Account lifecycle enum and controlled transition service.
- [x] Client account registration creates a PENDING_EMAIL account; active access is denied until email ownership is verified.
- [x] Email verification tokens: random 256-bit material, SHA-256 digest at rest, 24-hour expiry, single use.
- [x] Password-reset tokens: random 256-bit material, digest at rest, 30-minute expiry, single use and all-session revocation.
- [x] Generic public reset/resend responses and duplicate-registration response.
- [x] Login throttling keyed by HMAC(email + IP), with rolling window and temporary block.
- [x] Privacy-safe security event recording; IP and user-agent fingerprints are keyed hashes.
- [x] One-time CLI-only first-super-admin bootstrap; no public self-elevation.
- [x] Integration tests for registration, verification, reset, suspension, recovery and bootstrap.

### 3.3 — Sessions, MFA and recovery
- [x] Database-backed opaque session tokens; only token digests are stored.
- [x] Host-only __Host secure cookie on HTTPS; HttpOnly, SameSite and Path attributes; no Domain attribute.
- [x] Session-bound CSRF; anonymous double-submit CSRF plus strict Origin validation for pre-authentication actions.
- [x] Session rotation, logout, per-account revocation, 30-minute idle timeout and 8-hour absolute timeout.
- [x] TOTP MFA (RFC 6238), encrypted secrets, replay prevention, 5-attempt/15-minute enrollment expiry, 10 single-use recovery codes.
- [x] MFA challenges expire after five minutes and allow at most five attempts.
- [x] Account-wide MFA failure budget persists across separately issued challenges: five failed responses in a 15-minute rolling window trigger a 15-minute block; successful MFA clears the budget.
- [x] Elevated sessions are issued only from a recent, single-use, database-recorded successful MFA challenge; session rotation cannot raise assurance.
- [x] Privileged roles require MFA; MFA elevation rotates the session and issues auth level 2.
- [x] Required-MFA users cannot remove their last active factor; factor removal revokes sessions.
- [x] WebAuthn/passkey ceremonies implemented in PR #27 with locked `web-auth/webauthn-lib` 5.3.18, exact HTTPS origin/RP ID, required UV, one-time account/session-bound challenges, credential ownership/revocation, counter and backup-state handling, native browser helper, migration, negative MySQL integration tests and HTTP-level session-CSRF/origin/revocation tests. Exact-head PHP 8.5/8.6, Semgrep and secret scanning passed. Production remains disabled pending real cPanel vendor deployment/origin/browser/backup-restore verification.
- [ ] Benchmark Argon2id and session behavior on the selected cPanel host.

### 3.4 — Authorization and access control
- [x] Permission catalogue and explicit role assignments.
- [x] Global, own, agency and case scopes.
- [x] Deny-by-default evaluator; no wildcard grants.
- [x] MFA-required permissions fail closed below auth level 2.
- [x] Role assignment requires validated administrator sessions; high-impact roles require an independent second MFA-authenticated approver.
- [x] Account lifecycle and manual verification decisions require validated sessions and MFA-gated permissions.
- [x] Verification case review checks reviewer permission, case scope and MFA.
- [x] Cross-owner, cross-agency, cross-case, missing-scope and wildcard negative tests.
- [x] Audit and close the identified Phase 4–7 object/scope authorization gaps in PR #27 across concierge/booking operations, profile and media moderation/review, verification reviewer assignment and private payment coordination; add MySQL integration regressions for participant self-dealing, reviewer ownership/assignment and private-resource scope. Continue to treat host-specific deployment and independent review as separate gates.
- [ ] Time-limited break-glass workflow; not enabled in Phase 3.

### 3.5 — Age assurance and identity proofing
- [x] Fail-closed eligibility policy: only a passed, unexpired age result is eligible.
- [x] Provider webhook HMAC signature, timestamp tolerance, payload binding and event replay protection.
- [x] Minimal verification metadata; no raw identity documents, selfies or biometric templates are stored.
- [x] Human review, expiry, revocation, case history and provider outage fail-closed behavior at service layer.
- [ ] Select and contract an age/identity provider after entity, jurisdiction, legal basis, data protection impact and provider terms are reviewed.
- [ ] Complete DPIA and cross-border transfer review before production verification.

### 3.6 — Verification operations
- [x] Case creation, provider callback processing and manual decision service.
- [x] Reviewer permissions are separate from safety permissions.
- [x] Append-only decision event history for provider/manual decisions.
- [x] MFA and scoped dual-control role assignment.
- [ ] Reviewer/admin UI and operational queue are part of Phase 4+ admin implementation.

## Public endpoint and launch gates

The identity HTTP endpoints exist but are disabled by default. IDENTITY_PUBLIC_ENDPOINTS_ENABLED=false must remain unchanged until all of the following are true:

1. Operating entity, launch jurisdictions and permitted service classification are approved.
2. Selected cPanel host passes PHP 8.5+, Argon2id, OpenSSL, PDO MySQL, HTTPS, secure-cookie, memory and concurrency checks.
3. Database migrations and rollback/reapply tests pass on the actual host.
4. Mail delivery is configured and tested, including SPF, DKIM, DMARC, bounce handling and link-domain alignment.
5. Privacy notice, retention schedule, DPIA, age-assurance provider and cross-border controls are approved.
6. A manual security, accessibility and privacy review signs off the public identity flow.

No profile, companion, booking, payment or private-evidence route is exposed by Phase 3.

## Release acceptance

Engineering completion requires green PHP 8.5/8.6 CI, MySQL integration tests, migration rollback/reapply, Semgrep and secret scanning, and review of all changed code. Production activation is a separate gated decision. The absence of a selected identity/age provider and WebAuthn/passkey implementation is recorded, not concealed.
