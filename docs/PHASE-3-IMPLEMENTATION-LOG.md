# Phase 3 Implementation Log

## Status

Phase 3 kickoff branch: `phase-3/identity-access-foundation`.

Architecture, threat model, RBAC baseline, state machines and current standards research are recorded. The first code slice is limited to password-hashing and CSRF primitives. No account endpoints, database schema, sessions, MFA or verification provider are enabled yet.

## First implementation slice

Planned:
- PHP PasswordHasher using Argon2id when available and PASSWORD_DEFAULT fallback.
- Rehash detection using password_needs_rehash.
- CSRF token generation using random_bytes and constant-time verification using hash_equals.
- Unit tests written before implementation.

## Explicitly not implemented

No registration, login, email verification, password reset, database identity tables, session store, MFA, WebAuthn ceremonies, role assignment, authorization middleware, age/identity provider integration, identity evidence storage or public portal access.

## Verification

Record exact CI run IDs and outcomes after the first code slice passes PHP 8.5/8.6, MySQL integration, preflight, Semgrep and Gitleaks.
