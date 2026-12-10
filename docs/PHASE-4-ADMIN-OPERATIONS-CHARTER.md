# Phase 4 — Secure Administration and Operations Foundation

## Objective
Deliver the first usable, security-enforced internal control plane for Talyvane Pro. Phase 4 turns the Phase 3 identity, session, MFA, scoped authorization and verification services into an operational admin experience without widening access to restricted evidence or activating public identity flows.

## Product outcomes
1. Responsive, accessible Super Admin and staff console with consistent navigation.
2. Operational overview based on aggregate, privacy-minimised counts and system health.
3. Secure account directory with scoped search and account-state actions.
4. Verification operations queue with case assignment, review and decision history.
5. Security centre for session revocation, recent security events and privileged-role governance.
6. Website/theme configuration workspace that can preview existing Phase 2 themes without changing identity, permissions or business data.
7. Append-only administrative audit trail for all privileged mutations.

## Phase 4 boundaries
- Admin console disabled by default behind ADMIN_CONSOLE_ENABLED=false.
- Identity endpoints remain disabled by default behind IDENTITY_PUBLIC_ENDPOINTS_ENABLED=false.
- No public companion onboarding, public profile publication, booking, payments, rates, private evidence upload or raw identity-document storage.
- No admin role receives automatic access to raw ID documents, selfies, biometrics, private companion locations or safety case content.
- Verification reviewers see only minimum metadata required for their assigned case. Safety and verification scopes remain separate.
- Theme selection changes presentation tokens only; it cannot modify authorization, privacy, eligibility or business rules.
- Every mutation is authorized server-side using a live session and permission/scope check. Frontend hiding is not authorization.
- High-impact role grants continue to require two independent MFA-authenticated administrators. No break-glass bypass is introduced.

## Modules

### 4.1 — Admin application shell
- Admin route group, shared layout, responsive sidebar/top navigation, breadcrumb, page title and active-state handling.
- Server-side admin guard using opaque session cookie, live session lookup, active account check, verified email and explicit permissions.
- Privileged screens require auth level 2; expired or revoked sessions fail closed.
- Separate login, forbidden and unavailable states; no account enumeration.
- CSRF protection on every state-changing request; safe GET semantics.

### 4.2 — Overview dashboard
- Aggregate counts only: account states, verification queue volume, security events, pending review counts and system health.
- No PII in overview widgets; no raw email, precise IP, identity reference or private location.
- Query limits, bounded time windows and indexes; avoid expensive full-table scans on shared hosting.
- Dashboard data is derived from database state, not hard-coded demonstration metrics.

### 4.3 — Account administration
- Search by exact email or opaque account identifier with pagination and bounded query length.
- Show minimum account metadata, roles/scopes and verification status summary only.
- Account status transitions through AccountLifecycleService; never update status directly from controller SQL.
- Every action requires reason code, CSRF, permission and session validation; state transitions revoke sessions/tokens as already specified.
- No password viewing, credential reset by staff without approved recovery flow, or arbitrary impersonation.

### 4.4 — Verification operations
- Queue filtered by case type/status/age, bounded pagination and assigned-reviewer scope.
- Review service enforces reviewer permission, case scope, active account and MFA at service boundary.
- Decision reason codes and append-only history; dual control for exceptional overrides.
- Provider callbacks remain service-authenticated and idempotent; admin UI cannot forge provider results.
- Do not display or accept raw identity documents until provider, legal basis, DPIA, data retention, access model and secure evidence vault are approved.

### 4.5 — Security centre
- List recent security events with masked/minimised metadata.
- Revoke own or explicitly authorised target sessions through the session service.
- Display MFA enrollment state and privileged role assignments without revealing secrets or recovery codes.
- Audit privileged role changes and account-state changes.
- No raw tokens, password hashes, MFA secrets, full IP addresses or user-agent fingerprints in UI.

### 4.6 — Website and theme controls
- Preview all Phase 2 theme token sets and persist selected public theme configuration.
- Theme preview isolated from production publication until an explicit authorized publish action.
- Configuration values are allowlisted; never accept arbitrary CSS, HTML, JavaScript or remote asset URLs.
- Existing homepage collection badges remain a later content/profile module; no unverified VERIFIED or AVAILABLE labels can be manually asserted.

## Technical architecture
- PHP modular monolith, native PHP and MySQL/MariaDB; cPanel-compatible, no mandatory Node, Docker, Redis, AWS or VPS.
- Reuse Phase 3 Router, Request, Response, SessionService, AuthorizationService, RoleAssignmentService, VerificationService, AccountLifecycleService and SecurityEventRecorder.
- Add thin controllers and view models; business rules stay in services. Controllers do not accept actor IDs, role names or assurance levels as proof.
- Existing unified database and versioned migrations. No parallel database or per-module SQL schema.
- All list endpoints use bounded pagination, prepared statements and explicit scopes.
- No sensitive payloads in logs; audit events are append-only and reason-coded.
- New admin routes remain unregistered unless feature flag is enabled and request passes admin guard.

## Security and quality gates
- OWASP ASVS 5.0.0-informed verification; NIST SP 800-63-4 is an identity/authentication reference, not a certification claim.
- OWASP Top 10, access-control, session, CSRF, injection, XSS, IDOR, mass-assignment and audit integrity review.
- Unit and MySQL integration tests for positive and negative permissions, horizontal/vertical access, revoked/expired sessions, MFA downgrade, CSRF, case assignment, account transitions and audit writes.
- Test every admin route directly; hiding navigation items is not sufficient.
- Migration up/down/reapply tests and make verify.
- PHP 8.5 and 8.6 CI, Semgrep and full-history Gitleaks.
- Keyboard/mobile accessibility review and reduced-motion support.
- No production activation until entity/jurisdiction, legal, privacy, cPanel host, TLS, mail, backup/restore and provider gates are signed off.

## Acceptance criteria
1. Admin routes are feature-flagged off by default and return a non-disclosing unavailable response when disabled.
2. Every admin route enforces live session, active/verified account, explicit permission and required MFA at the server boundary.
3. Every list and detail query enforces object/agency/case scope and bounded pagination.
4. Every privileged mutation has CSRF, reason code, service-layer authorization and append-only audit.
5. Verification reviewers cannot access other cases, safety records, raw identity evidence or provider secrets.
6. Theme preview and publication cannot alter business/security policy.
7. Tests, migrations, lint, preflight, PHP 8.5/8.6 CI, Semgrep and Gitleaks pass.
8. Deployment and operational limitations are documented; production flags remain false.

## Deferred beyond Phase 4
- Public companion registration and onboarding.
- Companion profile editor, image/media upload, consent and rights-management workflows.
- Client and companion portals.
- Public profile discovery, search, badges and collections.
- Private enquiry, booking, scheduling, quotation and messaging.
- Payment-provider integration or payment processing.
- Raw identity evidence vault or biometric processing.
- Break-glass access and support impersonation.
