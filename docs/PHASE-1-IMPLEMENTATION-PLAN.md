# Phase 1 — Engineering Foundation

Status: implementation is code-complete in the Phase 1 branch, pending final CI/security verification on the latest head. Production host certification and repository-owner security settings remain external gates. Phase 1 is an independent implementation; no legacy source/assets are imported.

## Goals
Create a secure, testable, maintainable PHP modular-monolith foundation for current cPanel shared hosting, a single MySQL/MariaDB database, reproducible CI checks and incremental domain modules.

## Workstreams and disposition
1. Repository hygiene: implemented editor config, ignore rules, security/contribution policies and no licence until ownership and third-party rights are reviewed.
2. Runtime baseline: PHP 8.5 target, PHP 8.6 CI lane, explicit runtime/extension checks.
3. Application shell: public entrypoint, dependency-free autoloader, HTTP primitives, route handling, generic error responses and security headers.
4. Configuration: private environment loading, typed config, key generation, fail-closed preflight and no secrets in repository.
5. Quality: native tests, PHP lint, PHP 8.5/8.6 CI, MySQL 8.4 integration, Semgrep and Gitleaks.
6. Architecture: dependency-free PSR-4-style application namespace and core contracts.
7. Database foundation: PDO factory, migration interface/runner, checksum ledger, MySQL advisory lock and DDL transaction caveats. No domain tables or generated consolidated SQL until schema approval.
8. Operations: CLI preflight, private storage/logging, cPanel assumptions and deployment documentation. Actual host-specific validation remains pending.
9. Governance: contributor/security policies and PR checklist implemented. Main-branch ruleset, push protection and vulnerability-reporting settings remain owner-side actions.

## Deliverables
- Dependency-free autoloader and public entrypoint.
- Secure default response headers and deny-by-default server rules.
- Environment example, private environment loader and application-key generator.
- PDO MySQL/MariaDB connection baseline and migration infrastructure.
- CLI preflight, database health and migration commands.
- Unit and database integration test runner.
- PHP 8.5/8.6 CI and Semgrep/Gitleaks security workflows.
- Architecture, operations, security and exit documentation.

## Phase 1 acceptance
- PHP 8.5 tests/lint pass; PHP 8.6 forward lane passes.
- MySQL 8.4 migration integration test proves apply-once behavior and checksum-change detection.
- App preflight validates runtime/extensions, environment/debug, key, HTTPS production URL, DB config and private writable storage.
- Database connectivity is verified without public health disclosure.
- Requests route deterministically; unsupported methods return 405; unknown routes return 404.
- Security headers are centralized; CSP does not require unsafe-inline.
- Production errors do not disclose stack traces, secrets or filesystem paths.
- Semgrep and Gitleaks pass.
- Actual cPanel smoke test is documented but must be performed against the selected host before production deployment.
- GitHub main-branch ruleset and secret scanning settings must be applied by the repository owner.
- No domain feature or database schema is declared complete without ERD, tests and review.

## Explicit exclusions
No profiles, authentication, booking, payment, verification, CMS, admin dashboard or production business-domain database tables in this foundation phase. These follow after domain architecture, data classification and threat-model review.
