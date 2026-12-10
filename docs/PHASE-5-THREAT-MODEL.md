# Phase 5 — Public Discovery Threat Model

## Assets
- Public profile data and approved image renditions.
- Companion privacy, autonomy, media rights and publication consent.
- Application origin, canonical URL and search index reputation.
- Query availability and database capacity.

## Trust boundaries
1. Anonymous browser to public HTTP routes.
2. Public route/controller to Phase 4 public query and delivery services.
3. Public query to MySQL/MariaDB.
4. Public media route to private rendition storage.
5. Search engine crawlers to sitemap/robots/canonical metadata.
6. Browser locale preference to server-rendered interface strings.

## Principal threats and controls

| Threat | Control |
|---|---|
| Draft, suspended or ineligible profile exposed | Reuse Phase 4 public query; recheck eligibility at request time; fail closed |
| Rights revoked while browser/CDN retains image | Recheck each delivery; no shared caching until proven invalidation exists |
| SQL injection through search/filter/sort | Fixed filter allow-list, prepared statements, bounded values, fixed sort expressions |
| Enumeration of hidden profiles | Non-disclosing 404, no hidden IDs in output, rate-limited pagination/search |
| PII leakage through biography or metadata | Phase 4 content policy, explicit DTO, HTML escaping, no raw metadata/storage keys |
| Host-header poisoning in canonical URLs | Canonical URL built from trusted configured APP_URL |
| XSS via search query/profile copy | Context-specific escaping, strict CSP, no unsafe inline script |
| Duplicate/indexable filter URLs | Canonicalization, noindex on internal filter combinations, sitemap allow-list |
| Search resource exhaustion | Query length limits, page size cap, bounded result counts and a DB-backed HMAC-IP fixed-window rate limiter; raw IPs are not persisted |
| Public media path traversal | UUID-only rendition identifiers, database lookup, realpath containment, hash verification |
| Translation changes companion meaning | Translate interface labels only; no unapproved machine translation of authored content |
| Feature accidentally exposed before launch | `PUBLIC_DISCOVERY_ENABLED=false` by default and server-side enforcement |

## Data that must never be public
Raw identity evidence, biometrics, DOB, provider payloads, account IDs, email/phone/social handles, private contact fields, exact residential addresses, moderation notes, agency operational data, original media, original filenames, private storage keys, rights evidence references and unpublished revision IDs.

## Release constraints
Public discovery is code-complete only after tests and security checks pass. Public activation is a separate legal/privacy/safeguarding/operations decision. No public rates, booking, payment, availability guarantees or checkout.
