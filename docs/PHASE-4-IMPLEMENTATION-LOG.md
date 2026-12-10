# Phase 4 — Implementation Log

## Current delivery slice

Phase 4 has started on branch phase-4/admin-console-operations.

### Implemented
- Added ADMIN_CONSOLE_ENABLED=false to the environment template.
- Added a separate admin dashboard route, registered only inside the already gated identity runtime and only when the admin feature flag is enabled.
- Added live-session authentication and a global platform.settings.manage permission check that requires MFA assurance level 2.
- Added an aggregate-only overview service for account states, verification states, 24-hour security-event totals and active-session totals.
- Added a responsive admin dashboard presentation with no PII, raw identity evidence, password hashes, MFA secrets, tokens, private locations or full security fingerprints.
- Added no-store, private cache headers and X-Robots-Tag noindex/nofollow to the admin response.
- Added unit and MySQL integration coverage for renderer safety, aggregate-only output, MFA requirement and denial of ordinary clients.
- Added a CI smoke assertion that /admin remains 404 while the default feature flags are disabled.

### Not yet implemented
- Verification case assignment and queue operations.
- Account directory and status management UI.
- Security-event search and session revocation UI.
- Companion profile and publication-consent lifecycle.
- Media upload, rights, moderation and derivative pipeline.
- CMS, translations, theme configuration persistence and public footer policy controls.
- Private enquiry and concierge workflows.
- Admin audit UI and export controls.

## Safety boundaries
- ADMIN_CONSOLE_ENABLED defaults false.
- IDENTITY_PUBLIC_ENDPOINTS_ENABLED defaults false.
- The admin route is only registered inside the identity-enabled runtime; enabling the admin flag alone does not activate identity routes.
- Dashboard metrics are aggregate-only and require a live auth-level-2 global administrator session.
- Production activation remains a separate legal, privacy, host and operational approval.

## Verification
Verified on implementation commit 594b3bd4768e028d4022756b3f2c8d4752093e40: PHP 8.5 and 8.6 CI passed, including lint, 70 tests, MySQL 8.4 integration, preflight, database connectivity and route/asset smoke tests. Semgrep and Gitleaks passed. The draft PR checks are running separately.
