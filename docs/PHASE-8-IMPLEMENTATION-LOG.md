# Phase 8 — Implementation Log

## Status
Phase 8 started on `phase-8/globalisation-jurisdiction-registry`, based on main `30afbae695e8a35c027a66739d3c2cfa79405211`. This is an implementation branch, not a market activation.

## Entry gate verification
- Phase 0 engineering discovery/specification baseline is closed. Issue #25 remains open as an independent documentary provenance risk, explicitly excluded from the Phase 8 gate by the repository owner's instruction recorded in issue #28. This exclusion does not certify chain-of-title or authorize legacy material.
- Phases 1–7 implementation logs record merged code and CI/security evidence.
- Phase 3 passkey/authorization closure issue #24 is closed after PR #27; main log records post-merge PHP 8.5/8.6 CI and Semgrep/secret-scan success.
- Phase 7 payment coordination implementation is merged and disabled by default.
- No open PR was found at the previous repository checkpoint.

## Initial code slice
- Added schema for attributed country/subdivision reference data.
- Added versioned exact-jurisdiction/service policy registry with legal-evidence expiry and distinct creator/approver fields.
- Added append-only policy-event schema.
- Added exact-scope fail-closed evaluator. Reference-data rows do not grant access; parent policies do not flow down; ambiguous approvals deny.
- Added strict identifier unit tests.

## Verification still required
Run the full repository CI and security workflows on the final PR head. Continue with lifecycle controls, data import provenance, cross-phase enforcement, locale/currency/phone support, private quote snapshots and admin operations before Phase 8 closeout. No country or service is enabled by this branch.


## Subsequent implementation — policy lifecycle and enforcement

- Added MFA-gated jurisdiction policy permissions for the super-administrator role.
- Added a lifecycle service for draft creation, submission, independent approval, suspension and transactional supersession of prior approved versions.
- Enforced recent MFA assurance (five-minute step-up window), distinct creator/reviewer identities, exact scope, strict UTC effective windows, legal-evidence expiry and bounded audit reasons.
- Added scope-scoped MySQL advisory locks held across transaction commit to serialize version allocation and approval/suspension.
- Added integration coverage for dual control, policy version supersession, suspension denial and ordered lifecycle events.
- Enforced the exact-scope policy evaluator at profile publication, public profile listing/detail, media delivery, booking confirmation, public payment method/mark display and private payment operations.
- Updated integration fixtures to require explicit independent approvals for BOOKING, PROFILE_PUBLICATION and PAYMENTS.
- The reference-data importer/manifest and staging-promotion pipeline, locale/currency/time-zone/phone metadata ingestion, private quote/tax/FX snapshots, admin UI/controller and operations runbook remain incomplete. No country or service has been activated.

## Latest verification

The previous teardown-only fix passed PHP 8.5/8.6 and Security Analysis. The expanded lifecycle and cross-phase enforcement changes are now under CI on the current branch head; results must be checked before merge.


## Reference data pipeline and administration endpoints

- Added dataset import manifests with source publisher, release, exact artifact SHA-256, licence/attribution, importer version, source revision, UTC retrieval timestamp and SNAPSHOT/DELTA mode.
- Added staging records and append-only import events. The raw source artifact is hashed and discarded; only normalized records and provenance metadata persist.
- Added controlled promotion for country/subdivision codes, ISO 4217 currency metadata, BCP 47 locale tags, IANA time-zone identifiers and international calling codes.
- Snapshot promotion deactivates stale records before upserting the new release; delta promotion changes only supplied records. Country/subdivision and phone references are constrained by active country data.
- Added independent reviewer approval and third-operator promotion, each requiring a recent MFA session and explicit permission.
- Added protected policy/import inventories and CSRF-validated admin endpoints, wired behind ADMIN_CONSOLE_ENABLED.
- Added integration tests for all six dataset types, source checksum rejection, three-person approval and stale snapshot deactivation.
- No production reference datasets have been imported. Actual source/licence review and production promotion remain operational gates.

## Follow-up — localized reference display names

- Added the LOCALE_LABEL staged dataset type for CLDR-style localized labels keyed by display locale, target type (language, territory or currency) and target code.
- Added a provenance-bearing reference_locale_display_names table with dataset version, source URL, SHA-256, licence notice and import timestamp.
- Promotion remains subject to the existing independent reviewer and third-operator workflow; snapshot promotion deactivates stale labels for the dataset.
- Added integration coverage for staging, independent approval, promotion and retrieval of an English language label.
- Extended the dataset-key constraint through a forward migration; existing migration history is not rewritten.
- Source research: Unicode CLDR 49 is the current published specification release in the reviewed source set; CLDR defines localized language, territory and currency display names. The importer still accepts validated normalized records rather than fetching/parsing upstream archives automatically.
- This does not complete currency lifecycle metadata, phone-number validation, automated source adapters, private quote/tax/FX records, cross-phase enforcement expansion or the Super Admin UI.

## Follow-up — currency lifecycle and exact money primitives

- Added currency status metadata (CURRENT, HISTORIC, FUND) and optional validity dates to the reference currency table through a forward-only migration.
- Extended the currency importer to validate and promote status and validity windows; invalid dates and reversed validity intervals are rejected.
- Added deterministic decimal-string/minor-unit conversion and formatting without binary floating point, with bounded input and integer-range checks.
- Added integration coverage for a reviewed historical-currency import and unit coverage for half-up rounding, zero-minor-unit currencies, formatting and overflow/rejection cases.
- ISO 4217 precision metadata is not a tax rule, FX quote, cash-rounding increment or permission to transact. These remain separate requirements.
- PHP CI and Security Analysis are running for the current branch head; do not treat this change as verified until both finish successfully.
## Follow-up — conservative phone syntax normalization

- Added an explicit international E.164 syntax normalizer that requires a trusted calling code and rejects national-only input, mismatched prefixes, invalid characters, extensions and numbers outside the E.164 digit-count bound.
- Added unit coverage for Nigeria (+234), NANP (+1), mismatched country prefixes and malformed input.
- This is intentionally syntax normalization only. Google's libphonenumber documentation distinguishes possible/valid numbering-plan ranges from whether a number is currently assigned or reachable. A pinned PHP numbering-plan implementation and source-specific metadata import remain outstanding.
- No phone-number normalization is used as proof of identity, age, residency, ownership or consent.

## Latest continuation — booking/media enforcement, currency lifecycle and private financial schema

- Added a fail-closed BOOKING policy check before public booking intake creates a request. The evaluator requires an active reference jurisdiction and one current, independently approved exact-scope policy.
- Re-evaluate BOOKING approval when creating/responding to offers, publishing availability windows, reserving availability and confirming bookings. Static jurisdiction allow-lists remain an additional restriction, not a substitute for the database policy decision.
- Added MEDIA_PUBLICATION and PROFILE_PUBLICATION checks before media moderation approval, public rendition generation and public rendition delivery. Public media is denied when either exact-scope approval is absent, expired or suspended.
- Updated public discovery integration fixtures to include a distinct MEDIA_PUBLICATION approval. Added a booking-intake denial test for a known jurisdiction with no BOOKING approval.
- Corrected currency promotion so HISTORIC/FUND currencies and records outside their validity dates remain inactive. Expanded integration coverage for historic EUR validity metadata and localized currency labels.
- Restored the reference import integration test after an invalid edit had interrupted its three-operator workflow; coverage now exercises country snapshot replacement, subdivision, current/historic currency, locale, locale label, time zone, phone calling code, independent review, third-party promotion and checksum rejection.
- Added private financial schema tables for versioned price lists/items, rational tax rules, provenance-bearing FX snapshots and immutable private quote snapshots. Added exact integer/rational money primitives. These tables are not yet backed by a complete private pricing administration/quote service; no public price or quote endpoints were added.
- Made the locale display-name migration resumable and idempotent after identifying a partial-DDL retry hazard.
- PHP CI and Security Analysis must be checked on the final PR head after the current edits. Do not merge until PHP 8.5/8.6, migration/integration, Semgrep and secret-scan checks pass.

## Remaining Phase 8 closeout blockers

1. Implement source-specific reproducible acquisition/parsing adapters for SIX ISO 4217 XML, CLDR JSON and localized labels, suitable country/subdivision sources, and IANA tzdb. The current staging workflow validates supplied normalized records; it does not fetch or parse upstream archives.
2. Complete currency cash-rounding policy/import mapping and implement private price-list lifecycle, tax calculations, FX source capture/expiry, immutable quote creation and quote access control.
3. Complete national phone-number validation using a pinned numbering-plan library. The existing helper validates E.164 syntax and selected calling-code prefix only.
4. Implement time-zone alias canonicalization and release-pinned tzdb import validation.
5. Build the human-facing Super Admin UI for policy and reference-data administration.
6. Add positive/negative integration tests for media approval and rendition generation, all payment lifecycle transitions under policy revocation/expiry, stale references, overlaps, ambiguous approvals and cross-jurisdiction boundaries.
7. Verify the latest full PHP 8.5/8.6 and security workflows; Phase 8 remains in progress until the checks are green and each acceptance criterion is closed.

No jurisdiction, service, payment provider or market is activated by these code changes. External legal, safeguarding, privacy, provider and IP-provenance gates remain separate.


## Follow-up — currency cash-rounding metadata and service

- Extended normalized currency imports to accept and validate display name, symbol, cash-rounding increment (minor units) and rounding mode.
- Currency promotion now persists these values alongside ISO minor-unit precision and currency lifecycle metadata. Historic/fund or out-of-window currency rows remain inactive.
- Added a current-currency lookup/formatting service that refuses inactive, historic, withdrawn or out-of-validity currencies and applies the configured cash-rounding increment using integer arithmetic only.
- Added a database check constraint for positive cash-rounding increments and supported rounding modes, with resumable migration/rollback handling.
- Added integration coverage for NGN minor units, Naira display metadata, symbol, 5-kobo cash rounding and historic EUR rejection; unit tests cover HALF_UP, HALF_EVEN, DOWN and UP.
- This does not implement tax rules, FX sourcing/verification, or quote issuance and authorization.


## Follow-up — payment policy rechecks on private reads and transitions

- Private payment terms, instructions, receipt submission and administrator receipt-review paths now re-evaluate both exact-jurisdiction BOOKING and PAYMENTS approvals at access/transition time.
- Suspended policy hides terms/instructions/receipt queues and denies direct retrieval, acknowledgement, receipt submission and review; the integration suite now exercises these denial paths and restores the fixture approvals afterward.
- PHP 8.5 and PHP 8.6 unit/integration, preflight, database-connectivity and public-route smoke checks passed on commit `802bfcb0120e68a392507af130ebe54d7da7aa1a`. Security Analysis (Semgrep and secret scanning) also passed on that commit.
- Media approval/rendition positive and negative coverage, expiry-specific payment transition tests, source-specific data adapters, complete private pricing workflows and the Super Admin UI remain open.


## Follow-up — restricted Super Admin workspace

- Added the jurisdiction/reference-data administration page at `GET /admin/jurisdiction`, linked from the existing admin dashboard.
- The page renders policy draft/review/suspend/expire controls and the three-person reference-data staging/review/promotion workflow. Its controller obtains a fresh CSRF token, checks the existing admin-list permissions/MFA requirements, and sends no-store/private/noindex headers.
- Added a renderer test for the available controls, CSRF escaping and database-sourced XSS escaping.
- Full PHP 8.5 and PHP 8.6 CI passed on commit `25b1bd9be47a6a2c4605ec67a57e60a991b844f5`; Security Analysis (Semgrep and secret scanning) also passed on that commit.
- Private pricing, tax, FX and quote administration remains unimplemented; the new admin page does not activate a market or expose prices.
