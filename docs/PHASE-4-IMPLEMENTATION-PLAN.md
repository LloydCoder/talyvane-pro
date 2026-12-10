# Phase 4 — Implementation Plan

## 4.0 Reconcile Phase 3
- Confirm Phase 3 merge and green CI.
- Inventory identity, session, authorization and verification service contracts.
- Map every admin route to permission, scope and MFA requirements.
- Keep both ADMIN_CONSOLE_ENABLED and IDENTITY_PUBLIC_ENDPOINTS_ENABLED false by default.

## 4.1 Admin shell and overview — current delivery
- Route group and shared admin layout.
- Live opaque session validation and auth-level-2 global administrator permission.
- Aggregate-only account, verification, security-event and active-session metrics.
- no-store/private cache controls and noindex headers.
- Unit, integration and route smoke tests.

## 4.2 Verification operations
- Assigned-case queue and bounded pagination.
- Case assignment and reviewer-scope persistence.
- Decision forms routed through VerificationService.
- Append-only event history and negative cross-case tests.
- No raw evidence storage or broad evidence-vault access.

## 4.3 Account and security operations
- Exact-match account lookup with minimum metadata.
- Reason-coded status transitions through AccountLifecycleService.
- Security-event search with masking and bounded date ranges.
- Authorized session revocation and role governance with dual approval.

## 4.4 Companion profiles and media
- Owner-attributed profile drafts and separate adult-verification, identity-proofing and publication-consent state.
- Rights records for every media asset: owner/source, permitted channels, expiry, withdrawal and processing history.
- Private upload staging, MIME/content validation, size limits, metadata stripping, randomized object names and safe derivatives.
- Moderation workflow, image ordering, alt text, crop focal point and publication scheduling.
- No public display until adult eligibility, owner consent, media rights, moderation and jurisdiction checks all pass.

## 4.5 Content, themes and translation
- CMS pages for About, Services, Guidelines, Booking Policies, Privacy, Terms, Contact and Payment Policy.
- Draft/preview/publish and revision history.
- Original theme presets and allowlisted configuration; never accept arbitrary HTML/CSS/JS or remote asset URLs.
- Footer payment logos and approved policy copy only; no private payment details.
- Enforce the no-price invariant in public content and rendered pages.

## 4.6 Private enquiry and concierge
- Private inbox, assignment, status, internal notes and client-visible communication history.
- Screening, jurisdiction and consent checks before progression.
- Enquiry is not a booking; no automatic confirmation or availability promise.
- Retention-limited, object-scoped access.

## 4.7 Quality and closeout
- Positive and negative unit/MySQL integration tests for every domain boundary.
- Migration up/down/reapply, PHP 8.5/8.6 CI, Semgrep and full-history Gitleaks.
- Route-level authorization, accessibility, mobile and reduced-motion checks.
- Update implementation evidence and deployment notes.

## Required invariant
Hiding an admin control is not authorization. Each request and domain service must independently validate the live session, active account, verified email, permission, object scope and required MFA. No feature may expose raw identity evidence or imply that adult eligibility, companion consent, media rights or service legality can be inferred from an admin checkbox.
