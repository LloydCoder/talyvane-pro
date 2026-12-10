# Phase 4 — Administration and Operations Console

## Objective

Build the authenticated, permission-scoped operational console on top of Phase 3 identity, session assurance, RBAC, verification and audit foundations. The console is a management surface, not a bypass around domain services.

## Phase 4 boundaries

- No public rates, price lists, deposits, checkout, payment collection or payment instructions.
- Payment method logos and policy copy are public content only; private payment details, if ever lawful and approved, remain a separate admin-to-client communication workflow and are not stored in public content.
- Only verified adults may be made eligible for publication or booking-related consideration. An admin cannot override a failed, expired, missing or disputed age result.
- Companion profiles are controlled by the profile owner and must have recorded publication consent before public visibility.
- No raw identity documents, selfies, biometric templates or screening evidence are stored in the application database or public repository.
- All consequential admin actions require authorization at the domain-service boundary, audit events and appropriate MFA assurance.
- Keep the single unified MySQL/MariaDB schema and versioned migrations. No parallel databases or mandatory Redis, Node, Docker, AWS or VPS dependency.
- Keep public identity endpoints disabled until the documented Phase 3 legal, host, privacy and operational gates are signed off.

## Workstreams

### 4.1 — Admin shell and navigation
- Responsive admin layout with desktop sidebar, mobile navigation, breadcrumbs and contextual page actions.
- Dashboard cards for actionable work queues, not vanity metrics.
- Accessible keyboard navigation, focus states, reduced-motion support and clear empty/error/loading states.
- Admin-only routes protected by live sessions, RBAC scopes and MFA-required permissions.

### 4.2 — Verification and safeguarding operations
- Reviewer queue with status, age-result expiry, provider reference, risk flags and assignment.
- Case detail view showing minimum necessary evidence metadata and append-only decision history.
- Approve, reject, request-more-information and escalate actions routed through the Phase 3 VerificationService.
- Dual-control for sensitive overrides; no override can turn an unverified or failed age check into an eligible state.
- Record reason codes, actor, timestamp and before/after state.

### 4.3 — Companion profile and media administration
- Create/edit profile drafts, biography, approved services/experience categories, location display granularity, languages and availability notes.
- Profile owner attribution and explicit, versioned publication consent.
- Media upload pipeline with MIME/content validation, size limits, metadata stripping, randomized object names, private staging and safe derivatives.
- Admin moderation states: draft, pending review, approved, published, paused, rejected, archived.
- Homepage labels such as New, VIP, Featured and Verified are editorial labels, never substitutes for identity/age verification.
- Image ordering, alt text, crop focal point, captions and publish scheduling.
- Prevent accidental exposure of source uploads, EXIF GPS, private notes or internal IDs.

### 4.4 — Public content and theme management
- Page/content management for About, Services & Experiences, Client Guidelines, Booking Policies, Privacy, Terms, Contact and Payment Methods & Policy.
- Reusable blocks and draft/preview/publish workflow with revision history.
- Theme selector based on original, independently authored themes inspired by benchmark design patterns; do not copy protected source code, images, text or branding.
- Global header/footer settings, language labels and translation completeness status.
- Payment-method logos and policy copy may appear in public footers; no payment account identifiers, wallet addresses, card details or transfer instructions in public CMS.
- Explicit no-price invariant enforced by validation and tests across public content, profile data and templates.

### 4.5 — Enquiry and concierge workflow
- Private enquiry inbox with status, assignment, internal notes and client-visible response history.
- Statuses: received, screening-required, awaiting-client, under-review, accepted, declined, closed.
- Consent and safety review before progressing an enquiry; no auto-confirmation.
- Keep private communication records access-scoped and retention-limited.
- No public availability promise or automatic booking confirmation.

### 4.6 — Roles, audit and administration
- Role-aware navigation and server-side authorization for every read/write/export/download.
- Fine-grained permissions for profiles, media, content, enquiries, verification, settings and audit review.
- Dual approval for high-impact actions, emergency access disabled by default.
- Append-only audit events for privileged actions and sensitive record access.
- Admin session listing, revocation and security-event review using Phase 3 services.
- Export restrictions, redaction and access logging.

### 4.7 — Data and migration discipline
- Extend the unified database using additive, versioned migrations.
- Define foreign keys, unique constraints, state constraints, indexes, retention fields and soft-delete policy.
- Avoid duplicating identity, verification or authorization records already owned by Phase 3.
- Seed only synthetic development fixtures; never seed real profiles, contact details, identity evidence or payment credentials.

### 4.8 — Quality and release gates
- Unit and MySQL integration tests for every state transition and permission boundary.
- Negative tests for cross-owner access, cross-agency access, missing scope, expired sessions, insufficient MFA, revoked consent and unpublished media.
- Browser smoke tests for admin routes, responsive layouts, accessibility basics and no-price/no-payment-data invariants.
- PHP 8.5 and 8.6 CI, migration rollback/reapply, Semgrep and Gitleaks.
- Manual security, privacy, accessibility and safeguarding review before production activation.

## Suggested implementation sequence

1. Admin route group, authorization middleware/guard and layout shell.
2. Verification queue and case detail/actions.
3. Companion profile lifecycle and publication-consent model.
4. Media upload/moderation pipeline.
5. CMS, reusable themes and footer/payment-policy content.
6. Private enquiry/concierge queue.
7. Audit, admin settings and security operations.
8. Integration, accessibility, security and regression hardening.

## Phase 4 acceptance criteria

- No admin route is reachable without a valid active session and explicit permission.
- MFA-required operations fail closed below the required assurance level.
- Every sensitive read and mutation is scoped, authorized and audited.
- Profiles cannot publish without verified adult eligibility and current owner consent.
- No raw identity evidence is persisted.
- No prices, payment instructions, payment account details or checkout are exposed publicly.
- All public pages use the unified content/theme configuration and retain responsive, accessible behavior.
- CI, integration tests, migration rollback/reapply and security scans pass.
- Production activation remains a separate approval after jurisdiction, privacy, provider and hosting gates are satisfied.
