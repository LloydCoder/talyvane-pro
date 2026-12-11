# Phase 3 — Identity and Access Decisions

1. Separate identity concepts. Account ownership, authentication, age assurance, identity proofing, companion profile ownership and media-publication consent are independent records and states.
2. Argon2id only. Use PHP's standard password API with 19 MiB, two iterations and one lane. Fail preflight if the algorithm is unavailable.
3. No raw token persistence. Email verification, password reset, session and MFA challenge tokens are random; only digests are stored.
4. Server-side sessions. Use opaque session tokens in a database-backed store. Do not depend on PHP session files or a shared-hosting session handler.
5. Session limits. Thirty-minute idle timeout and eight-hour absolute timeout; session rotation is required after MFA elevation and password recovery.
6. CSRF. Use session-bound synchronizer tokens after authentication. Use a double-submit token and exact Origin validation for pre-authentication state changes. SameSite is defence in depth.
7. MFA. TOTP is implemented with encrypted secrets, replay prevention and one-time recovery codes. Passkeys are implemented as an additional second factor using locked web-auth/webauthn-lib 5.3.18; registration/assertion require user verification, exact origin/RP ID, short-lived single-use account/session-bound challenges and credential ownership checks. Counter anomalies are risk signals, not proof of cloning. Production activation remains disabled until cPanel vendor deployment and host-specific verification.
8. Authorization. Deny by default. Roles grant explicit permissions within global, own, agency or case scopes. No wildcard permission expansion.
9. Dual control. Super-admin, security-administrator, finance, verification-reviewer, safety-reviewer and agency-manager grants require two independent authorized administrators. First administrator bootstrap is CLI-only and one-time.
10. Verification privacy. Do not store raw ID documents, selfies or biometric templates. Store only minimum decision metadata and provider references as hashes.
11. Provider callbacks. Verify signatures, timestamps, provider/case binding and unique event IDs before applying a decision. Replay is rejected.
12. Fail closed. No age access when verification is absent, pending, failed, expired, revoked, malformed or provider state is unavailable.
13. Public activation. Identity endpoints are feature-flagged off by default. Code completion does not equal legal approval or permission to launch.
14. Deletion. Account deletion state can be requested, but irreversible erasure is reserved for the privacy/retention phase after legal holds and dependent records are considered.
15. Mail transport. A native PHP mail adapter is a baseline only. Production sender authentication, delivery monitoring and bounce processing remain deployment requirements.

16. Privileged assurance is server-derived. AAL2-style application sessions can only be issued by consuming a recent, single-use MFA challenge proof; generic session creation is level 1 and rotation preserves the prior level.
17. Sensitive authorization services accept server-side session tokens, not caller-supplied actor IDs or MFA levels. High-impact role changes require two distinct live MFA sessions.
18. TOTP encryption uses a domain-separated HKDF-derived key and AES-256-GCM associated data bound to both account and factor IDs; referrer policy is `no-referrer` to protect one-time identity links.
