# Phase 3 — Identity and Access Implementation Plan

## Phase objective

Build a secure identity, authentication, authorization and verification foundation before exposing account registration, companion onboarding, client portals or admin access.

## Workstreams

### 3.0 — Architecture and threat model
- [x] Distinguish account identity, authentication, age assurance, identity proofing, profile ownership and media-publication consent.
- [x] Define account and verification state machines.
- [x] Draft role/scope matrix and restricted-evidence boundary.
- [x] Research current NIST, OWASP, PHP, W3C, ICO and Ofcom sources.
- [ ] Confirm target operating entity and launch jurisdictions before provider procurement.

### 3.1 — Credential and CSRF primitives
- [x] PasswordHasher using PHP standard APIs, required Argon2id and rehash support.
- [x] CSRF token generator/constant-time verifier.
- [x] Tests for correct/incorrect passwords, salted hashes, legacy rehash, token shape, token mismatch and malformed values.
- [x] No database schema or public endpoints in this slice.
- [ ] Benchmark Argon2id latency and memory pressure on the selected cPanel host before production.

### 3.2 — Account lifecycle and email ownership
- [ ] Account repository and lifecycle service.
- [ ] Email verification with hashed, single-use, expiring tokens.
- [ ] Password reset with hashed, single-use, expiring tokens and enumeration-resistant responses.
- [ ] Login throttling and security event recording.
- [ ] Positive and negative tests for every state transition.

### 3.3 — Sessions, MFA and recovery
- [ ] Dedicated ADR for session storage/handler compatible with shared cPanel.
- [ ] Secure cookie configuration, strict mode, session rotation, idle/absolute expiry and per-session revocation.
- [ ] Mandatory MFA for privileged staff; WebAuthn/passkey and TOTP/recovery flows.
- [ ] Step-up authentication and account recovery.
- [ ] Session fixation, replay, revocation and MFA bypass tests.

### 3.4 — Authorization and access control
- [ ] Permission catalogue and explicit role assignments.
- [ ] Resource/agency/case scopes.
- [ ] Deny-by-default policy evaluator and route/service enforcement.
- [ ] Object-level authorization on reads, writes, exports, downloads and media.
- [ ] Cross-user, cross-agency and vertical privilege escalation tests.
- [ ] Dual-control and time-limited break-glass workflows for high-impact actions.

### 3.5 — Age assurance and identity proofing
- [ ] Jurisdiction and service-classification review.
- [ ] Provider due diligence and privacy/DPIA assessment.
- [ ] Provider adapter contract and webhook signature/replay protection.
- [ ] Minimal result metadata and restricted evidence design, if required.
- [ ] Human review, appeal, expiration, revocation and outage behavior.
- [ ] Fail-closed policy tests.

### 3.6 — Verification operations
- [ ] Restricted reviewer queue and case assignment.
- [ ] Separation of verification and safety case permissions.
- [ ] Immutable decision history, access audit and review controls.
- [ ] Admin MFA and dual approval.

## Release acceptance

Phase 3 is complete only when all relevant positive and negative tests pass, database migrations and rollback are tested, object-level access is proven, sensitive-data flows and retention are documented, provider callbacks are verified, manual accessibility and privacy review are complete, and the selected cPanel host passes deployment tests.

No public registration or login endpoint should be enabled until the account lifecycle, session and authorization controls are implemented end-to-end.
