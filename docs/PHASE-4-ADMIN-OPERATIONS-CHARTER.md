# Phase 4 — Profile Operations Console

## Objective
Build the authenticated, permission-scoped operational surfaces required for companion profile management, verification gates, media rights and moderation. The console is a management surface, not a bypass around domain services.

## Core modules
1. MFA-gated admin overview with aggregate-only operational metrics.
2. Verification queue and scoped reviewer assignment using Phase 3 verification records.
3. Companion-owned profile draft, revision, submission, withdrawal and publication-consent controls.
4. Media intake, owner-specific rights grants, private reviewer preview, manual content inspection and controlled renditions.
5. Profile moderation, jurisdiction decisions, category approval, editorial badges and agency affiliations.
6. Explicit public profile projection and publication/unpublication history.

## Deferred to later phases
- Full account directory, security-event investigation, session administration and advanced governance.
- CMS, reusable theme editing, translation workflow and public footer/payment-policy CMS.
- Private enquiry and concierge operations.
- Public discovery/search/profile pages and public media delivery routes (Phase 5).

## Non-negotiable boundaries
- No public prices, rates, deposits, checkout, payment collection, payment account identifiers or payment instructions.
- Payment logos and policy copy are public content only; private payment details are never stored in public CMS or shown publicly.
- Identity, adult eligibility, profile ownership, media rights and publication consent are independent states. Admin checkboxes cannot substitute for evidence or consent.
- No raw identity documents, selfies, biometric templates or screening evidence are stored in the application database or public repository.
- No admin role automatically receives raw evidence or safety-case access.
- All consequential reads and mutations are scoped and server-authorized. High-impact actions require MFA and dual approval where defined.
- Keep one unified MySQL/MariaDB schema, versioned migrations and native PHP/cPanel compatibility.
- ADMIN_CONSOLE_ENABLED, COMPANION_PORTAL_ENABLED and IDENTITY_PUBLIC_ENDPOINTS_ENABLED remain false by default.

## Acceptance
Every admin route validates a live active session, verified account, explicit permission, resource scope and required MFA at the server boundary. Every sensitive mutation uses CSRF, a reason code, a domain service and append-only audit. Positive and negative tests, MySQL migration rollback/reapply, PHP 8.5/8.6 CI, Semgrep, Gitleaks and accessibility review are required. Production activation is separate from code completion and remains gated by legal, privacy, provider and host approvals.
