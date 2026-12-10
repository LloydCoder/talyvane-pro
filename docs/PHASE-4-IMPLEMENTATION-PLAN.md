# Phase 4 — Implementation Plan

## Workstream order

### 4.0 — Reconcile Phase 3 contracts
- Confirm Phase 3 is merged and CI is green on the merge commit.
- Inventory every identity/session/authorization/verification service and its public methods.
- Map route-to-permission-to-scope-to-MFA requirements before building screens.
- Add explicit admin feature flag defaulting to false.
- Verify admin routes are not registered while the flag is false.

### 4.1 — Admin route and presentation foundation
- Build admin route group and route middleware/guard.
- Resolve session from host-only secure cookie; validate live server-side session.
- Enforce active account, verified email, permission and auth level.
- Add shared admin shell and accessible navigation.
- Add 401/403/404/503 responses that do not leak account or resource existence.

### 4.2 — Overview and system status
- Add bounded aggregate queries and dashboard view models.
- Include verification queue totals, account-state totals, security event totals and deployment health.
- Exclude PII and sensitive evidence from overview responses.

### 4.3 — Account operations
- Add exact-match account lookup and bounded pagination.
- Display minimum metadata and effective scoped roles.
- Add reason-coded account status transitions using AccountLifecycleService.
- Test session and token revocation after suspension/disablement.

### 4.4 — Verification queue
- Add assigned-case queue and detail view.
- Add decision action through VerificationService only.
- Preserve append-only event history and reviewer scope.
- Add tests for cross-case, cross-agency, wrong-role, low-assurance and replay attempts.

### 4.5 — Security centre
- Add security-event search with masking.
- Add authorized session revocation.
- Add role assignment view and dual-approval flow.
- Keep recovery codes, session tokens, password hashes and MFA secrets inaccessible.

### 4.6 — Theme configuration
- Add safe theme preview for the existing five token sets.
- Persist selected theme with a validated allowlist.
- Add separate draft/publish state and audit.
- Reject arbitrary CSS/HTML/JS and external asset URLs.

### 4.7 — Verification and closeout
- Unit, integration and route-level authorization tests.
- Migration up/down/reapply.
- PHP 8.5/8.6 full CI, Semgrep and Gitleaks.
- Keyboard, mobile and reduced-motion review.
- Update README, implementation log, operations notes and acceptance evidence.

## Required design principle
Treat every admin screen as a security boundary. A hidden button is not access control; each request and domain service must independently validate the live session, permission, scope, account state and required MFA. No feature may expose raw identity evidence or imply that adult eligibility, companion consent, media rights or service legality can be inferred from an admin checkbox.
