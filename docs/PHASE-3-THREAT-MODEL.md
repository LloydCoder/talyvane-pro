# Phase 3 — Identity and Access Threat Model

## Assets

- Password hashes and credential metadata.
- Email verification and password-reset tokens.
- Session identifiers and session records.
- MFA secrets, WebAuthn credential public keys and recovery-code hashes.
- User/role/permission assignments and agency scopes.
- Age-assurance results and provider case references.
- Identity-proofing metadata and any separately approved evidence.
- Verification decisions, appeals and audit events.
- Security configuration and provider callback secrets.

## Trust boundaries

Browser ↔ public PHP application; PHP application ↔ database; application ↔ email provider; application ↔ age/identity provider; provider callback ↔ public webhook endpoint; staff portal ↔ restricted verification/safety data.

## Threats and required controls

| Threat | Attack path | Required controls and tests |
|---|---|---|
| Credential stuffing | Reused leaked passwords against login. | Per-account and per-network throttling, generic responses, MFA, breached-password policy where approved, anomaly monitoring. |
| Account enumeration | Login, reset or registration responses disclose account existence. | Uniform response body/status/timing policy, side-channel email delivery, automated negative tests. |
| Password database disclosure | Attacker exfiltrates credential table. | Argon2id, unique salts via standard library, no plaintext/reversible storage, rehash policy, restricted DB access. |
| Session fixation | Attacker forces a known pre-auth session ID. | Strict session mode, regenerate on login and privilege changes, reject uninitialized IDs, regression tests. |
| Session theft/replay | Stolen cookie is reused. | Secure/HttpOnly/SameSite, TLS, idle/absolute expiry, session revocation, step-up MFA, no raw IDs in logs. |
| CSRF | Cross-site page causes a logged-in user's browser to perform a state change. | Synchronizer token, Origin/Fetch Metadata checks as defense in depth, safe HTTP method semantics, negative tests. |
| Horizontal IDOR | Client A changes an object ID to access Client B's record. | Object-level authorization on every request and download; cross-user denial tests. |
| Vertical privilege escalation | Ordinary user invokes staff/admin action directly. | Deny-by-default permission policy, route/service enforcement, privileged MFA, negative role tests. |
| Agency boundary breach | Staff from agency A queries agency B data. | Explicit scoped role assignments and resource relationship checks; cross-agency denial tests. |
| Privileged insider abuse | Staff views ID evidence or safety reports without a legitimate task. | Separate restricted permissions, time-limited reason-coded break-glass, two-person approval, immutable access logs. |
| Age-check bypass | Browser forges an adult flag or replays a previous result. | Server-side provider assertion, case/account binding, signature verification, expiry and revocation checks, replay tests. |
| Provider webhook forgery | Attacker submits a fake verification pass. | Signed callbacks, timestamp tolerance, event uniqueness, idempotency, schema validation and secret rotation. |
| Verification over-collection | Raw IDs, DOB or biometrics are retained unnecessarily. | Data minimisation, vendor due diligence, DPIA, field allowlist, retention enforcement and deletion tests. |
| False age rejection/bias | Automated provider misclassifies a person. | Documented accuracy/coverage, accessible challenge and human review, appeal state, provider monitoring. |
| Recovery takeover | Attacker steals/replays reset token or abuses support. | Hashed single-use tokens, expiry, generic responses, session revocation, staff identity checks and audit. |
| Denial of service by lockout | Attacker repeatedly locks a victim account. | Progressive throttling and risk-based challenges; avoid permanent account lockout solely from unauthenticated failures. |
| Audit leakage | Tokens, DOB or document data enter logs. | Structured event codes, context allowlist, redaction tests and Gitleaks. |

## Security invariants

1. No browser-submitted verification status is authoritative.
2. No protected route trusts UI visibility as an access control.
3. Every access decision is deny-by-default and object-scoped.
4. Every role/permission change is attributable and audited.
5. A session is rotated when authentication or privilege level changes.
6. Verification evidence is not available to ordinary application roles.
7. Age assurance, identity proofing, profile ownership and media consent are separate state machines.
8. Provider errors, timeouts and malformed callbacks never produce a pass.
9. Unknown, expired, disputed or revoked verification states fail closed where the state is required.
10. Secrets and personal evidence never appear in URLs, ordinary logs, analytics or public Git history.

## Required abuse-case test suite

- login with unknown email and known email yields indistinguishable public response;
- reset token invalid, expired, replayed and already-used;
- session ID changes after login, MFA and role elevation;
- revoked session cannot access protected route;
- CSRF missing, malformed, mismatched and valid token;
- client A cannot read/update/export client B's records;
- agency A staff cannot read agency B resources;
- content editor cannot invoke verification decision endpoint;
- Super Admin without evidence grant cannot read raw evidence;
- revoked or expired age assertion blocks access;
- forged, stale, replayed or wrong-account provider callback is rejected;
- provider outage does not pass verification;
- appeal creates a human-review event without silently changing the decision.

## Open decisions / blockers

- Operating legal entity and target jurisdictions.
- Applicable age-assurance and identity-proofing requirements by jurisdiction and service classification.
- Provider selection, data residency, processor agreement, security evidence and deletion guarantees.
- Retention periods and whether any evidence must be retained locally.
- Exact account/session storage strategy after cPanel host capability is confirmed.
