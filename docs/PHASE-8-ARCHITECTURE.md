# Phase 8 — Architecture and Data Contracts

## Bounded contexts

1. **Reference catalog:** country, subdivision, currency, language, timezone and phone metadata. It is descriptive and never authorizes an operation.
2. **Jurisdiction registry:** explicit country/subdivision/local jurisdiction hierarchy.
3. **Market policy:** versioned legal/service authorization for one exact jurisdiction and one service.
4. **Money and quotes:** private price lists, tax/FX snapshots and immutable quote records.
5. **Policy enforcement:** domain-level authorization at state transitions and public-data boundaries.

## Policy evaluation contract

The public API is a single service method such as:

    MarketPolicyService::isEnabled(string $jurisdictionCode, string $serviceCode, DateTimeImmutable $at): bool

and an assertion form that raises a domain exception for blocked transitions.

The evaluator must return DENY when:
- jurisdiction or service code is unknown;
- the exact jurisdiction/service state row is absent;
- state is not APPROVED;
- the current policy version is missing or inconsistent;
- policy is not effective at the requested instant;
- legal evidence reference is missing or expired;
- required typed policy fields are missing or invalid;
- policy payload is malformed or has an unsupported schema version.

Do not silently fall back to a parent jurisdiction. Do not interpret the absence of a DENY record as ALLOW.

## Versioning and audit

Use immutable policy-version snapshots plus a current-state pointer per jurisdiction/service. The pointer can be suspended immediately without deleting versions. State transitions append to a policy event ledger. The database transaction must lock the current-state row so two approvals/suspensions cannot race.

A policy version includes a schema version. New schema versions must not be interpreted by old code; unsupported schema versions fail closed.

The creator and approver must be distinct. Approval requires an active MFA session, explicit approval permission, legal evidence reference, legal evidence expiry, effective dates and valid service-specific payload.

## Jurisdiction scope

A country is an ISO 3166-1 alpha-2 node. Subdivisions use ISO 3166-2 where available. Internal UUIDs are stable primary keys; source codes are unique identifiers. Custom local jurisdictions require an explicit parent and source/approval evidence.

Policies are exact-match by default. Country-to-subdivision inheritance is prohibited unless a future schema explicitly represents a reviewed scope expansion. A policy for one US state, Canadian province or UK constituent jurisdiction must not affect another.

## Reference-data versioning

Each imported dataset records:
- dataset name and schema version;
- authoritative source and URL;
- upstream release/version/date;
- upstream licence/terms;
- import time;
- file checksum;
- importer version;
- row count and validation summary.

Imports are idempotent. Removed upstream entries are marked deprecated/withdrawn rather than physically deleted when referenced by policy, profile, quote or audit records.

## Money and quote invariants

- Amounts are integer minor units.
- Currency precision is sourced from the selected ISO 4217 dataset version.
- FX rates use a decimal/rational representation and preserve provider/source, base/quote currency, observation time and expiry.
- Rounding mode and intermediate precision are explicit and versioned.
- Transaction, settlement and reporting currencies are separate fields.
- Quotes snapshot line items, taxes, FX, rounding, policy version, price-list version, terms version, expiry and currency.
- Quote rows are immutable after issuance; corrections create a replacement quote with a reference to the prior quote.
- No public endpoint serializes a quote or price list.

## Service enforcement points

| Domain | Gate |
|---|---|
| Profile | submission and publication require exact PROFILE_PUBLICATION and applicable AGE_ASSURANCE policies |
| Discovery | public result requires current PROFILE_PUBLICATION policy for the profile jurisdiction |
| Media | public rendition/delivery requires MEDIA_PUBLICATION and current rights |
| Booking | submit/offer/confirm/reserve require BOOKING plus the service category policy |
| Payments | private instruction issue/retrieval/receipt require PAYMENTS and existing Phase 7 provider approval |
| Retention | retention job must apply the approved jurisdiction/data-class policy; missing policy never extends retention silently |

## Operational rules

- No market is seeded as APPROVED.
- Development/test policies are inserted only by test fixtures and never by production migrations.
- Policy imports and activation require explicit operator actions.
- Every public route and domain transition must use the policy service, not a copied SQL condition.
- No legal approval can be inferred from a provider's presence in a reference catalog.
