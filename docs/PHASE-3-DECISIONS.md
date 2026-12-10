# Phase 3 — Architecture Decisions

## Decision 1: Separate account identity from proofed identity

Status: Accepted.

The internal account principal is not a legal identity. Authentication proves control of an authenticator; identity proofing binds a claim to a real person. Age assurance, profile ownership and media-publication consent are independent records.

Reason: collapsing these concepts creates unsafe authorization shortcuts and over-collection.

## Decision 2: Prefer standard password APIs and Argon2id

Status: Accepted.

Use PHP `password_hash`, `password_verify` and `password_needs_rehash` with Argon2id. Argon2id is required; preflight blocks deployment if the runtime lacks support. Do not silently downgrade. Do not implement custom hashing.

Reason: standard APIs reduce cryptographic implementation risk and support algorithm upgrades.

## Decision 3: Opaque server-side browser sessions

Status: Accepted in principle; storage implementation pending ADR.

Do not use self-contained JWTs as the default browser session. Use server-side sessions with rotation, expiry and revocation. Choose the storage handler after cPanel compatibility and individual session-revocation requirements are tested.

## Decision 4: Deny-by-default, object-scoped authorization

Status: Accepted.

All protected actions require an explicit permission and object/scope check on every request. Admin UI visibility is not an authorization control. Global admin does not imply unrestricted evidence access.

## Decision 5: Do not select age/identity verification vendor yet

Status: Accepted.

Provider selection is blocked until operating entity, target jurisdictions, legal service classification, DPIA, processor terms, data residency, retention and deletion guarantees are known.

## Decision 6: Minimal verification outcomes; no default local evidence retention

Status: Accepted.

Prefer a provider assertion or eligibility outcome and retain only necessary metadata. Raw identity documents, dates of birth, selfie images and biometric templates are not stored in the general application database by default. Any exception requires separate legal, privacy, security and retention approval.
