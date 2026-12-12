# Phase 8 — Globalisation and Jurisdiction Activation

**Status:** In progress on `phase-8/globalisation-jurisdiction-registry`. No market or service is activated by this phase.

## Objective
Make the platform technically configurable across jurisdictions while requiring a current, independently approved legal/operational policy for every exact jurisdiction and service combination.

## Invariants
- Default decision is DENY. Reference-data presence is never market authorization.
- No country-to-subdivision inheritance or wildcard jurisdiction matching.
- Unknown, draft, review-pending, suspended, expired, superseded, incomplete or ambiguous policy state denies.
- A policy requires exact scope, version, effective window, legal evidence reference and evidence expiry.
- Creator and approver must be distinct identities; approvals require separate permission and MFA.
- Payment remains subject to Phase 7 provider approval AND Phase 8 jurisdiction/service approval.
- No public rates, tax, FX, payment details or quote endpoints.
- UTC timestamps, integer minor-unit money, deterministic rounding and immutable private quote snapshots.
- Reference datasets must carry source, version, checksum, import timestamp and licence/attribution.
- Native PHP/MySQL/cPanel deployment; no mandatory Node, Redis, Docker, AWS or VPS.

## Reference-data provenance

The authoritative source-selection, licensing, import-manifest, staging, review and change-control requirements are maintained in [PHASE-8-DATA-PROVENANCE.md](PHASE-8-DATA-PROVENANCE.md). In particular, do not redistribute the paid ISO Country Codes Collection; use permitted code elements and independently verified source metadata. Reference data never grants jurisdiction authorization.

## Workstreams
1. Reference-data model and reproducible import pipeline (countries, subdivisions, currencies, languages, time zones, phone metadata).
2. Exact-scope jurisdiction/service policy lifecycle and append-only audit events.
3. Central fail-closed policy evaluator.
4. Cross-phase enforcement at publication, media, booking, verification and payment boundaries.
5. Private localization, currency, pricing, tax and quote primitives.
6. MFA-protected administration, preview, suspension and cPanel operations.

## Current implementation slice
- [x] Versioned country and subdivision reference schema with dataset source/checksum/licence metadata.
- [x] Exact-scope jurisdiction/service policy schema with versioning, evidence expiry and independent approver columns.
- [x] Append-only policy-event schema.
- [x] Exact-scope policy evaluator: no parent fallback, no reference-data authorization, no ambiguous approvals, fail-closed for every incomplete or expired policy.
- [x] Strict jurisdiction and allow-listed service-code validation tests.
- [x] Policy create/submit/approve/suspend/expire lifecycle with two-person control, distinct creator/reviewer, recent MFA, permission checks, transactional state transitions, scope advisory locks and append-only lifecycle events.
- [x] Dataset staging, provenance manifests, checksum validation, snapshot/delta promotion and three-person import/review/promote control for country, subdivision, currency, locale, locale display names, time-zone and phone metadata.
- [x] Exact-scope enforcement at profile publication, public profile discovery/detail, booking intake, offer creation/response, availability publication, reservation, booking confirmation, public payment-method/mark display and private payment operations.
- [x] Media moderation approval, public rendition generation and rendition delivery now require both PROFILE_PUBLICATION and MEDIA_PUBLICATION approvals for the exact profile jurisdiction.
- [x] Private payment terms, instructions, receipt submission/review, and administrator receipt reads re-check both BOOKING and PAYMENTS policy; integration tests cover suspension fail-closed behavior.
- [ ] Complete positive/negative integration coverage for media approval and rendition generation, and add expiry/reinstatement coverage for every payment transition.
- [x] Currency lifecycle metadata (current/historic/fund status and validity window) with source-versioned import and promotion.
- [x] Deterministic decimal-string to integer minor-unit conversion and reverse formatting; no binary floating point.
- [x] Private financial schema foundation for versioned price lists/items, tax rules, rational FX snapshots and immutable private quote snapshots; no public pricing endpoints.
- [ ] Private pricing administration/workflows, quote calculation/issuance/expiry, tax inclusion/exclusion, FX capture/verification and private quote authorization/serialization.
- [x] Currency cash-rounding increment/mode import, validation, active-currency lookup and deterministic minor-unit rounding service; tax and FX policy workflows remain separate (not implied by ISO minor-unit precision).
- [x] Locale display-name dataset model with release/source/checksum/licence metadata and independently reviewed promotion.
- [x] Conservative E.164 syntax normalization requiring an explicit international prefix and matching trusted calling code; it does not claim national numbering-plan validity or number assignment.
- [ ] Full national-number parsing/validation through a pinned numbering-plan library.
- [ ] Reproducible source-specific adapters/downloaders for SIX ISO 4217 XML, CLDR JSON/locale labels, ISO country/subdivision sources and IANA tzdb; current pipeline accepts operator-supplied normalized records and does not fetch/parse upstream archives.
- [ ] Time-zone alias canonicalization and release-pinned tzdb import/validation.
- [ ] Private pricing/tax/FX/quote snapshots.
- [x] MFA/CSRF-protected administration APIs, import/policy inventories and operations runbook.
- [x] Human-facing Super Admin UI for jurisdiction policies and reference-data imports, linked from the admin dashboard and protected by MFA authorization, CSRF, no-store/noindex headers and audited service actions.
- [ ] Super Admin workflows/UI for private price lists, tax rules, FX snapshots and quote issuance.

## Security and privacy
Do not store full legal opinions or sensitive personal data in the policy registry. Store controlled evidence references and metadata. Do not treat an uploaded document or reference dataset as legal approval without review. Public APIs and serializers must omit private commercial data.

## Acceptance
PHP 8.5/8.6 CI, MySQL migration/integration tests, dependency audit, Semgrep and secret scanning must pass. Every enforcement point has deny-path tests. No market is activated by the implementation PR.

## External gates
Jurisdiction-specific counsel, operating entity, activity classification, age assurance, safeguarding, privacy/DPIA, provider approvals, host capability and independent IP provenance remain human/operational decisions. Issue #25 remains open and excluded from the Phase 8 entry gate by the owner's explicit project instruction; no unlicensed legacy assets or template code may be imported.
