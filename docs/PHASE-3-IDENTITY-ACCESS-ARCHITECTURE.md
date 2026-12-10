# Phase 3 — Identity, Authentication, Authorization and Verification Architecture

## Status

Phase 3 kickoff architecture. This document establishes contracts and controls before account tables, authentication endpoints or verification-provider integrations are built. The first implementation slice is limited to dependency-free password-hashing and CSRF-token primitives.

## Scope

Phase 3 establishes:
- internal account identity and account lifecycle;
- authentication credentials and recovery;
- server-side sessions, MFA and passkeys;
- RBAC plus resource-level authorization;
- adult age assurance;
- real-world identity proofing where required;
- verification review, evidence boundaries and audit events.

Companion profiles, public media publishing, bookings, payment processing and full portals remain later phases.

## Non-negotiable separations

These are different facts and must never be collapsed into a single `verified` flag:

| Concept | What it establishes | What it does not establish |
|---|---|---|
| Account identity | An internal account exists in this application. | The account holder's legal identity or age. |
| Authentication | The claimant controls an enrolled authenticator. | That the claimant is the real-world person named on a document. |
| Age assurance | The claimant meets the required age threshold for a jurisdiction/service. | Their full legal identity, profile ownership or media rights. |
| Identity proofing | Evidence supports a real-world identity claim at a defined assurance level. | Consent to publish a profile or any image. |
| Profile ownership | The account is authorised to manage a particular companion profile. | Permission to publish every asset on that profile. |
| Media publication consent | A defined asset may be published for defined purposes/channels/time. | Age assurance, identity proofing or consent to an unrelated service. |
| Jurisdiction eligibility | The relevant service/account is allowed under the current legal policy. | Any of the preceding identity facts. |

Each state is independently recorded, expires or is revoked independently, and is evaluated at the point of access or publication.

## Trust boundaries

1. Unauthenticated browser and public network.
2. PHP application and request boundary.
3. Credential and session services.
4. Primary MySQL/MariaDB database.
5. Private storage and restricted verification-evidence vault, if ever required.
6. Email delivery provider.
7. Age-assurance provider.
8. Identity-proofing provider.
9. Staff/admin interfaces.
10. External provider webhook callbacks.

External inputs, including provider results, email links, browser-submitted status fields and uploaded evidence, are untrusted until validated server-side.

## Account lifecycle

Proposed account states:
- `INVITED`
- `PENDING_EMAIL`
- `ACTIVE`
- `LOCKED`
- `SUSPENDED`
- `DISABLED`
- `DELETION_PENDING`
- `DELETED`

A user can be ACTIVE while a separate age or identity check is pending/expired, but protected product access remains blocked until all applicable eligibility predicates pass. Account status never implies age or identity verification.

Registration policy:
- Client accounts: email ownership confirmation and age assurance before access to any adult-only functionality where required by the applicable jurisdiction.
- Companion accounts: invitation/application workflow; age assurance, identity proofing, profile-ownership review and media permissions are separate checks.
- Staff and privileged accounts: invitation-only, verified work contact, identity assurance proportionate to access, mandatory MFA.
- No public Super Admin registration or self-assigned privileged role.

## Authentication

### Passwords

- Use PHP `password_hash()`, `password_verify()` and `password_needs_rehash()`.
- Argon2id is a required runtime capability, using at least OWASP's baseline parameters: 19 MiB memory, two iterations and one lane.
- Preflight blocks deployment when Argon2id is unavailable; do not silently downgrade to `PASSWORD_DEFAULT` or bcrypt.
- cPanel EasyApache 4 lists the `argon2` PHP extension as an available option, but the selected host/account must enable it and the actual domain runtime must be tested.
- Benchmark hash and verification latency on the selected shared host under realistic concurrency. The 19 MiB memory setting applies per hash operation; rate limiting and resource monitoring are mandatory. Do not lower the security cost silently to accommodate an undersized host.
- Never implement custom password hashing, manual salts, reversible password encryption or fast hashes.
- Password policy must allow long passphrases, reject known-compromised values where a privacy-safe method is approved, avoid arbitrary composition rules and avoid periodic resets absent compromise or risk.
- Password policy and hash configuration are separate: validation rules must not be embedded in the hasher.

### Email ownership and recovery

- Verification and reset tokens are generated with a cryptographically secure random generator.
- Store only token hashes, not raw tokens.
- Tokens are purpose-bound, single-use, time-limited and invalidated after successful use or replacement.
- Responses do not reveal whether an email address has an account.
- Reset completion revokes active sessions and requires a new authentication.
- Never put credentials, session IDs, reset tokens or verification evidence in logs or analytics.

### MFA and passkeys

- MFA is mandatory for Super Admin and privileged staff.
- Prefer WebAuthn/passkeys for phishing-resistant authentication where supported.
- TOTP may be an additional factor or recovery path; secrets must be encrypted at rest and never logged.
- Recovery codes are random, single-use and stored as hashes.
- SMS is not accepted as the sole MFA method for privileged accounts.
- Require step-up authentication for high-impact operations such as role changes, evidence access, sensitive exports and security-setting changes.

## Session management

Decision: use opaque, server-side browser sessions, not self-contained JWTs for ordinary web sessions.

Required controls:
- HTTPS-only Secure, HttpOnly, SameSite cookie; omit the Domain attribute unless a reviewed cross-subdomain requirement exists.
- `session.use_strict_mode=1`, `session.use_only_cookies=1`, `session.use_trans_sid=0`.
- Rotate the session identifier after authentication, MFA completion, password reset, privilege elevation and other trust-level changes.
- Enforce both idle and absolute expiry.
- Support individual-session and all-session revocation.
- Revoke sessions on account suspension, password reset, credential compromise and privileged role changes.
- Never treat a session ID alone as a user identity; resolve it to a server-side session record.
- Keep session contents minimal: internal user ID, CSRF state, auth level and required short-lived workflow context only.
- Do not store raw session IDs in database records, logs or analytics.

The final storage handler and timeouts require a dedicated ADR and shared-cPanel test. No session table is created in this kickoff slice.

## Authorization

Use role-based grants with resource attributes and relationship checks (RBAC + ABAC/ReBAC where appropriate).

Every protected request must evaluate:
1. authenticated principal and current account state;
2. permission for the requested action;
3. object ownership or explicit assignment;
4. agency/operational scope where applicable;
5. current verification and jurisdiction state;
6. authentication assurance and MFA freshness for sensitive actions;
7. any required approval or dual-control state.

Deny by default. Check every request and every object access, including API, download, export, image, AJAX, background and administrative paths. A hidden button is not authorization.

No single `is_admin` flag, role hierarchy by implication or broad "admin can see everything" shortcut. Role assignments are explicit, scoped, time-bounded where appropriate and audited. Restricted identity evidence and confidential safety cases have separate permissions from ordinary Super Admin access.

## Verification architecture

### Age assurance

The platform needs a reliable adult-eligibility result, not necessarily a full date of birth. Prefer a provider assertion or other jurisdiction-approved method that returns the minimum required claim (for example, `over_18 = true`) rather than retaining document images or biometric templates.

Store only the minimum operational metadata:
- internal user reference;
- provider and method;
- jurisdiction and policy version;
- provider case/reference ID;
- result and assurance method/level;
- completed, expiry and revocation timestamps;
- human reviewer and reason code where applicable;
- challenge/appeal status.

Do not retain date of birth, ID number, document image, selfie or biometric output unless a documented legal/operational requirement justifies it and a separate restricted-evidence design has been approved.

### Identity proofing

Identity proofing is distinct from age assurance. It may be required for companion profile ownership, staff access or other defined risk. Store provider outcome, assurance level, jurisdiction, case reference and lifecycle metadata. Do not copy raw evidence into the general application database.

### Provider integration

- Initiate verification server-side; never trust a browser-submitted `verified=true`.
- Verify provider callback signature, timestamp, event identity and expected account/case binding.
- Enforce replay resistance and idempotent event processing.
- Treat provider data as untrusted until schema and signature checks pass.
- Keep a provider adapter boundary; do not couple domain policy to one vendor.
- Support manual review, appeal, expiration, revocation and provider outage.
- No provider is selected in Phase 3 kickoff.

### Fail-closed policy

If age assurance is required and is missing, pending, expired, revoked, disputed or unavailable, deny protected access. If identity proofing is required for a particular action, deny that action until the required result passes. Never convert provider outage into an automatic pass.

## Data model — proposed, not yet approved

Candidate tables:
- `users`
- `password_credentials`
- `email_verification_tokens`
- `password_reset_tokens`
- `sessions`
- `mfa_credentials`
- `recovery_codes`
- `roles`
- `permissions`
- `role_permissions`
- `user_role_assignments`
- `age_assurance_results`
- `identity_proofing_results`
- `verification_cases`
- `verification_events`
- `verification_appeals`

These names are conceptual. Before migrations: complete ERD, data dictionary, field classification, retention matrix, access matrix, state machines, unique constraints, indexes, FK strategy and deletion/restore plan. No Phase 3 business table or consolidated SQL is created in the kickoff slice.

## Privacy and retention

- No raw ID documents or biometric templates in the general database.
- Separate restricted evidence storage only if necessary and approved.
- Keep age-check data purpose-bound; never reuse it for advertising, profile scoring or unrelated profiling.
- Document lawful basis, notice, processor contract, cross-border transfer and retention before provider selection.
- Provide an accessible challenge and human-review path for inaccurate or disputed results.
- Do not expose precise location, legal name, date of birth or verification evidence in public pages, URLs, logs or analytics.

## Phase 3 exit criteria

- Account lifecycle and credential state transitions are explicit and tested.
- Password hashing uses Argon2id when available and supports safe rehashing.
- Email verification and reset tokens are hashed, single-use, expiring and enumeration-resistant.
- Session fixation, revocation, idle/absolute expiry and cookie attributes are tested.
- MFA is mandatory for privileged staff; passkeys are supported or an explicit staged plan is documented.
- CSRF protection is integrated on every state-changing route.
- RBAC and object-level authorization deny cross-user, cross-agency and vertical privilege escalation.
- Age assurance and identity proofing are separate, server-verified, auditable and fail-closed.
- No raw verification evidence is exposed or retained without explicit approved design.
- Positive and negative tests, migration tests, Semgrep, Gitleaks and cPanel runtime checks pass.

## Implemented service boundary — Phase 3

The following code is now present on the Phase 3 implementation branch:
- AccountService, AccountLifecycleService, AuthenticationService, LoginThrottle and BootstrapAdminService.
- SessionService, SessionPolicy, SessionCookie, SessionGrant and SessionIdentity.
- MfaService and RFC 6238 Totp.
- AuthorizationService, AuthorizationPolicy and dual-control RoleAssignmentService.
- VerificationService, VerificationPolicy and HmacWebhookVerifier.
- IdentityHttpController provides registration, verification, password recovery, login, MFA and logout endpoints. They are registered only when IDENTITY_PUBLIC_ENDPOINTS_ENABLED=true; the repository default is false.

The implementation stores no raw session token, verification token, password-reset token, MFA recovery code, raw identity document or biometric template. The MFA secret is encrypted using AES-256-GCM with a key derived from APP_KEY.

This is an engineering implementation, not an authorization to launch. The operating entity, jurisdictions, verification vendor, privacy assessment, actual cPanel runtime, mail delivery and passkey support remain external gates.
