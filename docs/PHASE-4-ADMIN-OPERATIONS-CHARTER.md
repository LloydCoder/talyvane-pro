# Phase 4 — Administration and Operations Console

## Objective
Build an authenticated, permission-scoped operational console on top of Phase 3 identity, session assurance, RBAC, verification and audit foundations. The console is a management surface, not a bypass around domain services.

## Core modules
1. Admin shell and navigation: responsive desktop/mobile layout, accessible keyboard navigation, breadcrumbs and explicit empty/error states.
2. Operations overview: aggregate account, verification, session and security metrics only.
3. Verification operations: scoped queues, case assignment, review decisions and immutable decision history.
4. Account administration: exact-match lookup, minimum metadata and reason-coded status changes via AccountLifecycleService.
5. Companion profile and media administration: owner-controlled drafts, versioned publication consent, rights records, safe media staging, moderation and withdrawal propagation.
6. Content and theme management: draft/preview/publish, revision history, translations, header/footer settings and safe theme allowlists.
7. Private enquiry and concierge operations: scoped assignment, internal notes, consent/safety checks and explicit client communication.
8. Security and governance: audit review, session revocation, dual approval and role-aware navigation.

## Non-negotiable boundaries
- No public prices, rates, deposits, checkout, payment collection, payment account identifiers or payment instructions.
- Payment logos and policy copy are public content only; private payment details are never stored in public CMS or shown publicly.
- Identity, adult eligibility, profile ownership, media rights and publication consent are independent states. Admin checkboxes cannot substitute for evidence or consent.
- No raw identity documents, selfies, biometric templates or screening evidence are stored in the application database or public repository.
- No admin role automatically receives raw evidence or safety-case access.
- All consequential reads and mutations are scoped and server-authorized. High-impact actions require MFA and dual approval where defined.
- Keep one unified MySQL/MariaDB schema, versioned migrations and native PHP/cPanel compatibility.
- ADMIN_CONSOLE_ENABLED and IDENTITY_PUBLIC_ENDPOINTS_ENABLED remain false by default.

## Current implementation slice
The first Phase 4 delivery implements the disabled-by-default admin route, MFA-gated global admin overview, aggregate-only dashboard service, responsive admin presentation, no-store/noindex response controls and CI/integration tests. Remaining modules are tracked in the Phase 4 implementation plan and log.

## Acceptance
Every admin route must validate a live active session, verified account, explicit permission, resource scope and required MFA at the server boundary. Every sensitive mutation must use CSRF, a reason code, a domain service and append-only audit. Positive and negative tests, MySQL migration rollback/reapply, PHP 8.5/8.6 CI, Semgrep, Gitleaks and accessibility review are required. Production activation is separate from code completion and remains gated by legal, privacy, provider and host approvals.
