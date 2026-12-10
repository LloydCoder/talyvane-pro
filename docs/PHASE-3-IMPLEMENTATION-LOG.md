# Phase 3 Implementation Log

## Status

Phase 3 is active on `main`. The kickoff architecture and first security-primitives slice merged in PR #4:
https://github.com/LloydCoder/talyvane-pro/pull/4

Architecture, threat model, RBAC baseline, state machines and current standards research are recorded. The first code slice implements password hashing and CSRF-token primitives only.

## First implementation slice — merged

- `Talyvane\\Identity\\Security\\PasswordHasher` uses PHP's standard password APIs with Argon2id only.
- Argon2id uses 19 MiB memory, two iterations and one lane; preflight blocks deployment if the PHP runtime lacks the algorithm.
- Password hash verification and rehash detection are supported.
- `Talyvane\\Core\\Security\\CsrfToken` creates 32-byte cryptographically random tokens and validates exact matches using `hash_equals`.
- CSRF token storage/session binding is intentionally not implemented until the session handler is designed.
- Application preflight reports Argon2id runtime availability.
- Tests were written before implementation.

## TDD evidence

- Red: the seven new primitive tests failed before the classes existed, as expected.
- Green: local PHP 8.4.24 passed all seven primitive tests; new PHP classes passed `php -l`.
- GitHub CI: 42 tests passed, 0 failed on PHP 8.5 and PHP 8.6.
- MySQL 8.4 migration integration, application preflight, DB connectivity and HTTP smoke tests passed on both lanes.
- Semgrep: 0 findings across 23 PHP files and 23 rules.
- Gitleaks: 235 commits scanned; no leaks found.
- [PHP CI run](https://github.com/LloydCoder/talyvane-pro/actions/runs/48516824189)
- [Security Analysis run](https://github.com/LloydCoder/talyvane-pro/actions/runs/48516824188)

## Explicitly not implemented

No registration, login, email verification, password reset, database identity tables, session store, MFA, WebAuthn ceremonies, role assignment, authorization middleware, age/identity provider integration, identity evidence storage or public portal access.

## Next slice

Account lifecycle, email verification and password reset token storage. Before implementation, define the data dictionary, retention rules, enumeration-resistant response contract, throttling design and migration tests.