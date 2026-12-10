# Phase 1 Exit Checklist

Phase 1 code implementation is complete and verified. It is the engineering foundation only; it is not a production deployment or legal/IP certification.

## Code and CI — complete

- [x] PHP 8.5 baseline and PHP 8.6 forward CI matrix.
- [x] Dependency-free autoloader, HTTP request/response/router primitives.
- [x] Restrictive security headers and generic production exception response.
- [x] Private environment configuration loader and typed configuration access.
- [x] PDO MySQL factory: exception mode, native prepares, utf8mb4, no persistent connections, multi-statements disabled where supported.
- [x] Database health check for CLI use only.
- [x] Migration interface, ordered PHP migration runner, checksum ledger and MySQL named lock.
- [x] Explicit documentation of MySQL DDL implicit commits and forward-recovery expectations.
- [x] Private log writer with sensitive-context redaction and event-code-only messages.
- [x] CLI runtime preflight, database check, migration status and migrate commands.
- [x] Root fallback access-deny rules and private-directory deny rules.
- [x] PHP CI with MySQL 8.4 integration service.
- [x] Semgrep PHP static analysis and Gitleaks full-history scanning workflows.
- [x] 26 unit/integration tests pass on PHP 8.5 and PHP 8.6.
- [x] All preflight checks and database connectivity check pass in CI.
- [x] cPanel deployment and operational guidance.

## External release gates — still required

- [ ] Inspect actual cPanel host: Apache version, PHP handler, PHP 8.5 availability, PDO MySQL, Fileinfo, OpenSSL, MySQL/MariaDB version, document-root control and .htaccess overrides.
- [ ] Run documented HTTPS and private-path smoke tests on that host.
- [ ] Configure GitHub main-branch ruleset: require PRs, require PHP 8.5/8.6 CI, Semgrep and Gitleaks, resolve review conversations, block force pushes and deletions.
- [ ] Enable repository secret-scanning alerts and push protection in GitHub Settings.
- [ ] Confirm private vulnerability reporting is enabled.
- [ ] Record a successful database backup and restore test.
- [ ] Complete IP provenance and written contributor assignment review before commercial redistribution.

## Scope deliberately excluded

No user accounts, authentication, sessions, profiles, identity checks, client or companion portals, services CMS, search, bookings, enquiries, payment processing, admin dashboards, customer data, or business-domain database tables are implemented in Phase 1.

Phase 2 may begin after PR #2 is merged. The external gates above remain mandatory before production deployment or commercial distribution.
