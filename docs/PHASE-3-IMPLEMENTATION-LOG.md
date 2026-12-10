# Phase 3 Implementation Log

## Status

Phase 3 kickoff branch: `phase-3/identity-access-foundation`.

Architecture, threat model, RBAC baseline, state machines and current standards research are recorded. The first code slice implements password hashing and CSRF-token primitives only.

## First implementation slice

- `Talyvane\\Identity\\Security\\PasswordHasher` uses PHP's standard password APIs with Argon2id.
- Argon2id is required at runtime with 19 MiB memory, two iterations and one lane; preflight blocks deployment if the PHP Argon2 extension is unavailable.
- Password hash verification and rehash detection are supported.
- `Talyvane\\Core\\Security\\CsrfToken` creates 32-byte cryptographically random tokens and validates exact matches using hash_equals.
- CSRF token storage/session binding is intentionally not implemented until the session handler is designed.
- Tests were written before implementation.

## TDD evidence

- Red: the seven new primitive tests failed before the classes existed, as expected.
- Green: local PHP 8.4.24 run passed all seven new primitive tests; both new PHP classes passed `php -l`.
- Full Phase 3 branch CI is running on PHP 8.5/8.6, MySQL 8.4 and security analysis; record final run IDs when complete.

## Explicitly not implemented

No registration, login, email verification, password reset, database identity tables, session store, MFA, WebAuthn ceremonies, role assignment, authorization middleware, age/identity provider integration, identity evidence storage or public portal access.

## Next slice

Account lifecycle, email verification and password reset token storage. Before implementation, define the data dictionary, retention rules, enumeration-resistant response contract, throttling design and migration tests.
