# Phase 5 — Public Discovery and Profile Presentation

## Objective

Expose only Phase 4-published, currently eligible companion profiles through a responsive, accessible, multilingual public discovery experience. The Phase 4 query and media services are the only source of public profile facts; Phase 5 must not bypass their eligibility gates.

## Workstreams

### 5.0 — Discovery threat model and route contract
- Define the public route map, query parameter allow-list, pagination limits, canonical URL rules and feature flags.
- Add `PUBLIC_DISCOVERY_ENABLED=false` and `PUBLIC_DISCOVERY_INDEXING_ENABLED=false` by default; indexing cannot override the discovery flag.
- When disabled, public discovery, detail and rendition routes return non-disclosing 404/noindex behavior.
- Keep the existing homepage noindex until launch approval.

### 5.1 — Public discovery query
- Add a read-only query service that selects only `PUBLISHED` profiles that pass current Phase 4 publication eligibility.
- Support free-text search over public display name/headline/approved biography, controlled category, country and broad region.
- Use parameterized SQL, explicit filter allow-lists, deterministic ordering, bounded pagination and a DB-backed HMAC-IP rate limit; search only approved public snapshot fields.
- Never search or filter raw identity, moderation notes, private contact fields, exact addresses, private media keys or payment data.
- Exclude expired, suspended, withdrawn, revoked-rights, unverified or otherwise ineligible profiles at request time.

### 5.2 — Public listing and detail routes
- Register `/companions`, `/companions/{slug}`, `/media/r/{renditionId}`, `/sitemap.xml` and `/robots.txt`; add accessible listing, filter, pagination, empty and error states.
- Add SEO-friendly slug detail routes; canonical URLs are generated from configured APP_URL, not request Host.
- Use explicit public DTOs and context-appropriate escaping; do not serialize DB rows.
- Include noindex until public discovery is explicitly enabled.
- No public prices, availability promises, booking, payment instructions or checkout.

### 5.3 — Controlled public media delivery
- Wire the Phase 4 `MediaDeliveryService` behind a public route.
- Recheck current account, age/identity, consent, jurisdiction, moderation, rights, retention and rendition integrity on every request.
- Use a cache policy that does not permit stale public copies after rights revocation; no shared CDN caching until an invalidation model is proven.
- Serve only JPEG renditions, with nosniff, safe content disposition and no storage path disclosure.

### 5.4 — SEO and index controls
- Add canonical tags, unique titles/descriptions, Open Graph metadata and safely JSON-encoded ProfilePage structured data. Only unfiltered English page 1 and English profile pages can be indexable.
- Add sitemap generation that includes only currently eligible published slugs.
- Add robots.txt/noindex controls tied to the public discovery feature flag.
- Prevent internal search/filter URLs from creating duplicate indexable pages.

### 5.5 — Multilingual experience
- Extend the existing language selector and interface-string dictionary.
- Keep the selected locale in supported URLs or a safe preference mechanism.
- Translate interface labels and system messages only.
- Do not machine-translate companion-authored biography/headline without explicit approval and review; original text remains authoritative.

### 5.6 — Accessibility, performance and release verification
- WCAG 2.2 AA: semantic landmarks, labels, keyboard filters, focus states, contrast, accessible pagination and status announcements.
- Responsive image dimensions and lazy loading; no external tracking scripts.
- Unit and MySQL integration tests for search, pagination, eligibility, escaping, canonical metadata, robots/sitemap and media revocation.
- PHP 8.5/8.6 CI, Semgrep, Gitleaks and route/asset smoke tests.
- Production feature flag remains false until legal, privacy, safeguarding and operational gates are approved.

## Entry conditions
Phase 4 merged in PR #7. Its merged head passed 80 tests with 0 failures on PHP 8.5 and 8.6, application preflight, database connectivity, route/asset smoke tests, Semgrep and full-history Gitleaks.

## Implementation status

The route/controller integration, query filters, safe public projection, profile detail, controlled rendition route, robots/sitemap endpoints, HMAC-derived database rate limiting, multilingual interface labels, responsive discovery stylesheet and SEO metadata are implemented on `phase-5/public-discovery`. Feature and indexing flags remain off by default. Final CI, review and synchronization with `main` are still required before this phase can be closed.

## Exit criteria
- Public listing and detail routes use only Phase 4 public-safe read models.
- Every result and rendition rechecks live publication eligibility.
- Cross-query injection and pagination abuse tests pass.
- Public output contains no private identifiers, direct contacts, precise locations or internal moderation/verification data.
- Feature flag off means no discovery exposure and noindex.
- All tests and security workflows pass on both supported PHP CI lanes; route/asset smoke tests verify disabled-by-default behavior.
