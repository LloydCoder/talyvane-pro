# Phase 5 — Implementation Log

## Status

Implementation is on branch `phase-5/public-discovery` (Issue #8). Public route/controller integration and supporting query, media, renderer, stylesheet and rate-limit components are implemented. This is not a merged phase closeout: final PHP 8.5/8.6 CI, security checks, review and synchronization with `main` must pass first.

## Implemented

- Anonymous listing and slug-detail routes, with a public media-rendition route.
- `robots.txt` and sitemap endpoints, both governed by discovery and indexing flags.
- Both flags default to false; disabled listing/detail/media endpoints return non-disclosing 404 responses with noindex headers.
- Explicit filter allow-list, bounded search/category/country/region/page/locale input, deterministic sort and parameterized SQL.
- Search limited to public snapshot display name, headline and biography fields.
- Phase 4 publication, age, identity, consent, moderation and media-rights gates reused for list, detail and rendition requests.
- HMAC-derived IP rate-limit buckets in a dedicated MySQL table; raw client IP addresses are not stored.
- Canonical URLs derived from configured APP_URL, noindex on filtered/paginated/non-English discovery, safe ProfilePage JSON-LD and sitemap allow-list.
- English, French, Spanish and German interface labels; language switching preserves discovery filters.
- Responsive discovery and profile presentation stylesheet with visible focus states and reduced-motion handling.

## Security and privacy controls

- No public prices, payments, booking, availability promises or checkout.
- No direct contact details, exact residential addresses, identity evidence, provider payloads, internal moderation fields or private storage paths in public output.
- Public rendition delivery rechecks live eligibility, validates file containment and content hash, sends JPEG only, and uses no-store caching.
- APP_URL is configuration-controlled; production requires HTTPS.
- The discovery feature requires APP_KEY, database migrations and configured private media storage before activation.

## Verification and remaining gates

- The first integrated CI pass exposed a migration-interface defect; it was corrected by implementing the required non-transactional migration declaration.
- A subsequent CI run passed unit and MySQL integration tests, application preflight and database connectivity but failed the route/asset smoke step. A diagnostic smoke run is being used to isolate the failing assertion.
- No manual browser/screen-reader audit, real cPanel deployment, production rate-limit/load test, malware scanner integration, formal WCAG audit, legal review, DPIA or penetration test is claimed.
- Feature activation and search-engine indexing remain separate approvals; both flags remain false by default.
