# Phase 8 — Globalisation and Jurisdiction Activation

**Status:** In progress. Issue #28. No market or service is activated by this phase.

## Objective

Make Talyvane Pro technically configurable across countries and subnational jurisdictions while ensuring that each service is unavailable in a jurisdiction until the exact market/service policy has current legal, safeguarding, provider and operational approval.

Global reference data is not permission to operate. A country appearing in a currency, language, phone or timezone catalog must never activate that market.

## Founder constraints

- All markets and services default to **DENY**.
- No country, state, province or city is presumed cleared.
- No implicit inheritance from country to subnational jurisdictions. A broader scope must be explicitly represented and approved.
- Unknown, suspended, expired, incomplete or unreviewed policies fail closed.
- No public rates, public FX rates, public tax detail, public payment methods, payment credentials, wallet addresses, QR codes, payment links or public quotes.
- Phase 7 provider approvals remain independent requirements; Phase 8 cannot override them.
- Payment coordination remains disabled by default.
- Do not generate legal copy or interpret law as approved. Each activated policy needs current jurisdiction-specific legal evidence and accountable human approval.
- Preserve the existing PHP/MySQL/cPanel architecture. No mandatory AWS, Redis, Docker, Node or background worker service.

## Workstreams

### 8.1 Global reference data

Maintain versioned, reproducible, attributed catalogs for:
- Country and subnational jurisdiction identifiers and parent relationships.
- Currency alpha/numeric codes, minor units, rounding metadata and historical/deprecated status.
- BCP 47 language tags and localized display names.
- IANA timezone identifiers and timezone database version.
- International telephone parsing, validation and E.164 normalization.
- Dataset source, source version, import timestamp, checksum and licence/attribution.

Reference data and market authorization are separate bounded contexts.

### 8.2 Jurisdiction registry

Represent country, subdivision and any later local jurisdiction as explicit nodes with parent IDs. Store source codes separately from internal IDs. Jurisdiction lookup must reject unknown, ambiguous, inactive and malformed codes.

No policy may implicitly apply to descendants. A country-wide policy must explicitly declare its approved scope and evidence; otherwise an exact subnational policy is required.

### 8.3 Market/service policy governance

Policy lifecycle: DRAFT → REVIEW_PENDING → APPROVED, with separate SUSPENDED, EXPIRED and SUPERSEDED states.

Each immutable policy version records:
- exact jurisdiction and service code;
- enabled/disabled decision and typed policy payload;
- effective-from and effective-until;
- legal evidence reference, reviewer and evidence expiry;
- creator, approver, approval timestamp and reason;
- version and dataset dependencies.

The creator cannot approve their own policy. Every transition appends an immutable audit event. Suspension must take effect immediately and must not delete historical versions.

### 8.4 Service enforcement

Use one fail-closed policy evaluator at domain boundaries and public-data boundaries:
- profile submission/publication and public discovery;
- media review, rendition and public delivery;
- booking submission, offers, confirmation, availability and reservation;
- private payment instruction issuance, retrieval and receipt workflows;
- age assurance, safeguarding and data retention;
- future membership, advertising and communications features.

Draft creation may remain available where safe. Public exposure and service execution require a currently approved policy for the exact jurisdiction/service combination.

### 8.5 Localisation and money

- Persist timestamps in UTC and IANA timezone IDs separately.
- Persist canonical BCP 47 language tags, not translated display strings as identifiers.
- Normalize phone numbers to E.164 while retaining the user's original display input only where needed.
- Store money in integer minor units; do not use binary floating point for monetary values.
- Separate transaction, settlement and reporting currencies.
- Keep price lists private and versioned.
- Snapshot FX source, rate, timestamp, expiry, rounding method, tax basis, policy version and terms version into immutable private quotes.
- Public serializers, public APIs, discovery indexes, logs and analytics must not disclose private price/FX/tax/quote data.

### 8.6 Administration and operations

- MFA-gated policy creation, approval, suspension and audit access.
- Distinct permissions for authoring, approval, suspension and audit.
- Impact preview before activation/suspension.
- Explicit reason, actor, timestamp and version for each state change.
- cPanel-compatible import, backup, restore, cron and retention instructions.

## Definition of done

1. Reference catalogs are versioned, reproducible and licence-attributed.
2. Reference data never activates a market.
3. Unknown jurisdiction/service, missing or expired legal evidence, expired policy, suspended policy and incomplete payloads return DENY.
4. Policy creation/approval is two-person; self-approval is impossible under concurrency.
5. Policy versions and audit events preserve history.
6. Exact jurisdiction scope is enforced without implicit fallback.
7. Profile, media, discovery, booking and payment boundaries call the policy evaluator.
8. Phase 7 provider approval and Phase 8 market approval are both required for payment coordination.
9. Public endpoints cannot disclose private price, FX, tax or quote snapshots.
10. Monetary arithmetic is deterministic and integer-based.
11. Tests cover unknown, suspended, expired, missing, overlapping, stale, unauthorized, self-approval and cross-jurisdiction cases.
12. PHP 8.5/8.6 CI, security analysis and cPanel preflight pass.

## Release boundary

Phase 8 code completion does not activate any market. Live activation requires current local legal advice, safeguarding and age-assurance sign-off, privacy/retention approval, payment-provider approval where relevant, and host/deployment verification.

Issue #25 is excluded from the Phase 8 gate by the repository owner's explicit instruction. It remains a separate provenance/third-party-rights risk and is not certified as resolved. No unlicensed legacy template code or assets may be introduced.
