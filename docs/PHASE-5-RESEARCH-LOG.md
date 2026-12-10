# Phase 5 — Research Log

## Security and web standards
- OWASP ASVS 5.0.0 remains the application verification baseline: https://owasp.org/www-project-application-security-verification-standard/
- OWASP Input Validation Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Input_Validation_Cheat_Sheet.html
- OWASP Cross Site Scripting Prevention Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html
- OWASP SQL Injection Prevention Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/SQL_Injection_Prevention_Cheat_Sheet.html
- W3C WCAG 2.2: https://www.w3.org/TR/WCAG22/

## Implementation implications
- Search filters are a strict allow-list, not arbitrary SQL column names; unknown query keys are rejected.
- Search matches only public snapshot display-name, headline and biography fields.
- Anonymous listing, detail and media requests are rate-limited using HMAC-derived IP buckets; raw IPs are not persisted.
- Discovery and indexing are independently disabled by default. Only unfiltered English page 1 and English profile pages are indexable.
- Free text is length-bounded and parameterized; sorting uses fixed expressions.
- Public HTML uses context-aware escaping and strict CSP.
- Canonical URLs are built from trusted configuration, not the request Host header.
- Search results and media requests reuse Phase 4 eligibility checks.
- Noindex and sitemap output are controlled by the public-discovery feature flag.
- Public media uses no shared caching until rights-revocation invalidation is proven.
- Companion-authored text is not machine-translated without explicit approval.

## Research limitation
This log records standards and implementation direction. It is not a formal WCAG audit, SEO certification, penetration test or legal review.
