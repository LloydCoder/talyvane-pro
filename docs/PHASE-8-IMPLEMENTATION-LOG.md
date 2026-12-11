# Phase 8 — Implementation Log

**Status:** In progress. Issue #28. Branch: phase-8/globalization-jurisdiction-activation.

## Starting baseline

- Phase 3 PR #27 merged as c86c2370616675a3e4891a3130f30f0645bca458.
- Exact Phase 3 head passed PHP 8.5/8.6 CI (153 passed, 0 failed), Semgrep and full-history secret scanning.
- Phase 6 and Phase 7 implementation remain merged.
- Issue #25 is excluded from this phase gate per owner instruction; source provenance/third-party rights remain separate and unresolved.
- No existing global reference-data or market-policy implementation was found in the main tree at Phase 8 kickoff.
- No market is active. Payment coordination and WebAuthn remain disabled by default.

## Research decisions

- Use ISO 3166 identifiers for country/subdivision references, but obtain display names from CLDR/Symfony Intl rather than copying ISO country-name datasets.
- Use SIX Group's ISO 4217 Maintenance Agency data for currency alpha/numeric codes and minor units; import current and historical lists with version/checksum metadata.
- Use BCP 47 and the IANA Language Subtag Registry for language tags.
- Use CLDR for localized names, preserving Unicode/CLDR licence notices.
- Use IANA tzdb identifiers and record the runtime tzdb version; store UTC timestamps separately from timezone IDs.
- Use ITU E.164 semantics with maintained libphonenumber metadata for international phone normalization.
- Use integer minor units and explicit decimal/rational FX arithmetic. No binary floating point for money.
- Market policies are exact-jurisdiction, versioned, time-bounded and default-deny. No automatic country/subdivision inheritance.
- Market approval is independent of Phase 7 provider approval; payment remains unavailable unless both gates permit it.

## Candidate dependencies under review

- symfony/intl 8.2.x (MIT component; Unicode/CLDR data notices retained).
- giggsey/libphonenumber-for-php-lite 9.0.x (Apache-2.0; mbstring required).
- Final exact versions are subject to lockfile generation, Composer audit and PHP 8.5/8.6 CI.

## Work completed

- Added Phase 8 charter, architecture, source/licence register and implementation log.
- Created issue #28 and branch phase-8/globalization-jurisdiction-activation.
- No production market policy or payment method has been activated.

## Remaining work

1. Add dependency lock and deterministic reference-data import.
2. Add jurisdiction/reference schemas and import validation.
3. Implement versioned default-deny policy registry, dual-control approval and append-only events.
4. Add locale, currency, timezone and phone-number services.
5. Add private pricing, tax/FX snapshots and immutable quote model.
6. Enforce exact market policies across profile, discovery, media, booking and payment boundaries.
7. Add MFA/CSRF-protected admin operations, audit and cPanel runbooks.
8. Run full PHP 8.5/8.6, security, privacy-leakage and cPanel preflight checks.

## Activation boundary

Code completion is not market approval. All markets/services remain disabled until jurisdiction-specific legal, safeguarding, age-assurance, privacy/retention, provider and operational evidence has been reviewed and approved by authorized people.
