# Phase 4 — Profile Operations Console

## Objective

Deliver the operational controls required to manage companion profile lifecycle, verification gates, media rights and moderation. This is a domain-specific staff workspace built on Phase 3 identity, session assurance, RBAC and verification. It is not the full back-office CMS or concierge suite.

## Implemented workstreams

- Admin shell, aggregate-only overview and role-aware navigation.
- Verification queue, assignment and review using Phase 3 verification records.
- Companion profile owner portal: draft, save, submit, withdraw and consent controls.
- Profile moderation queue, reviewer assignment, revision-bound decisions and reason-coded history.
- Media review queue, private case-scoped preview, manual content inspection, rights checks and rendition creation.
- Jurisdiction decisions, controlled categories, audited editorial badges and agency affiliations.
- Publication gate and explicit public profile projection.

## Phase 4 exclusions and ownership by later phase

- Full account directory, security-event investigation and session administration: later account/security operations phase.
- CMS, theme editor, translation management and public payment-policy publishing: content-management phase.
- Private enquiry and concierge workflow: enquiry/concierge phase.
- Public discovery, profile listing/detail routes, filters, SEO and public media delivery route: Phase 5.
- Booking, payment, rates, deposits, checkout and payment instructions remain excluded.

## Security boundaries

- Every admin action is checked in the domain service, not merely hidden in the UI.
- Profile moderator actions require MFA and explicit case scope; global publication and compliance operations require the relevant global permission and MFA.
- Media originals are outside the web root. Reviewer preview requires a valid session, current case scope and active publication-purpose rights.
- Public profile and media projections are explicit allow-lists and fail closed on current eligibility checks.
- Admin/companion/identity endpoints remain disabled by default.
- No raw identity evidence, biometrics, DOB, personal contact details, precise residential location or provider payloads are stored in public profile records.
- No public prices, payment instructions, payment account identifiers or checkout.

## Acceptance

- Owner isolation and assigned reviewer isolation are tested against MySQL.
- Consent version and revocation, media-rights grant/revocation, publication gating and public projection are covered by tests.
- Migrations reverse in dependency order and migration history is preserved.
- PHP 8.5/8.6 CI, Semgrep and Gitleaks pass.
- Production activation remains separate and requires jurisdiction, privacy, safeguarding, provider and hosting sign-off.
