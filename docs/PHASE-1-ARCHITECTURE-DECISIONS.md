# Phase 1 Architecture Decisions

## ADR-001: PHP modular monolith

Status: accepted baseline.

Use a PHP modular monolith with explicit domain boundaries and a single MySQL/MariaDB database. No mandatory cloud service, Node build chain, Docker, Redis or external queue. Modules share central identity, authorization, audit and transaction boundaries. Avoid cross-module direct SQL coupling.

## ADR-002: Public document root

Status: accepted baseline.

The preferred Apache document root is the repository's `/public` directory. Application source, configuration, migrations, tests, logs and private storage remain outside the web root. A root `.htaccess` fallback denies direct access to sensitive paths and rewrites requests into `/public` for hosts where document-root selection is unavailable. The selected host must be smoke-tested; rewrite rules alone are not proof of isolation.

## ADR-003: Runtime baseline

Status: accepted baseline.

Target PHP 8.5 for the first cPanel-compatible release, with PHP 8.6 as a forward-compatibility CI lane. Verify the actual hosting OS, PHP handler and extensions before deployment. Avoid PHP 8.6-only syntax until the production host supports it.

## ADR-004: Dependency minimisation

Status: accepted for the initial foundation.

No runtime package dependencies are introduced in the first slice. A small PSR-4-compatible autoloader and native PHP test runner keep the initial foundation deployable on shared hosting without Composer. Add dependencies only with pinned versions, licence review, vulnerability review, SBOM entry and a demonstrated need.

## ADR-005: Security headers

Status: accepted baseline.

Apply security headers centrally. Initial CSP is self-hosted and excludes `unsafe-inline` and `unsafe-eval`; external scripts, analytics, fonts, payment widgets or media providers require explicit CSP and privacy review. HSTS is emitted only on HTTPS requests. Production errors return a generic response and a random reference; logs must not contain request bodies or personal data.

## ADR-006: No business schema yet

Status: accepted.

Do not create domain tables until the ERD, data dictionary, role/object permission matrix, retention schedule and migration conventions have been reviewed. One database and one migration history remain mandatory.
