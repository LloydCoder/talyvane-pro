# Phase 1 — Engineering Foundation

Status: started after Phase 0 engineering-baseline closure. Phase 1 is independent implementation; no legacy source/assets are imported.

## Goals
Create a secure, testable, maintainable PHP modular-monolith foundation that runs on current cPanel shared hosting, uses a single MySQL/MariaDB database, has reproducible local/CI checks, and is ready for incremental domain modules.

## Workstreams
1. Repository hygiene: editor config, ignore rules, security policy, contribution rules, no licence until ownership and third-party rights are reviewed.
2. Runtime baseline: PHP 8.5 target, PHP 8.6 forward CI lane, explicit extension/environment checks.
3. Application shell: public document root, front controller, bootstrap, dependency-free HTTP primitives, route registration, error handling and security headers.
4. Configuration: environment-driven configuration; no secrets in repository; fail-closed production configuration.
5. Quality: deterministic tests, syntax checks, GitHub Actions, dependency/licence/secret scanning as suitable.
6. Architecture: PSR-4 module boundaries, core contracts, service provider registration, no cross-module direct SQL.
7. Database foundation: PDO connection factory, migration interface/runner, migration ledger, transaction safety and generated consolidated SQL. Do not add business tables before ERD approval.
8. Operations: cPanel install assumptions, writable storage separation, logging redaction, backup/restore and deployment documentation.
9. Governance: contributor assignment gate, PR review checklist, security issue process and release checklist.

## Initial deliverables
- Composer metadata and PSR-4 autoload.
- Public entrypoint and minimal router/response/request primitives.
- Secure default response headers and deny-by-default server configuration.
- Environment example and secret-safe ignore rules.
- Native PHP test runner initially, avoiding unnecessary production dependencies.
- CI workflow for supported PHP lanes and static syntax checks.
- Architecture decision record for runtime and document-root assumptions.

## Phase 1 acceptance
- No code outside the public document root is directly web-accessible.
- PHP 8.5 tests and lint pass; PHP 8.6 forward lane passes when available.
- Requests route deterministically; unsupported methods return 405; unknown routes return 404.
- Security headers are applied centrally; CSP does not require unsafe-inline.
- Production errors do not disclose stack traces, secrets or filesystem paths.
- No secrets or sensitive personal data in Git history.
- All tests run in CI; no skipped/disabled tests.
- cPanel smoke test is documented and performed against the selected host before release.
- No domain feature or database schema is declared complete without tests and review.

## Explicit exclusions
No profiles, authentication, booking, payment, verification, CMS, admin dashboard or production database tables in this first foundation slice. Those are later phases after architecture and threat-model review.
