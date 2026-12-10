# Phase 2 — Public Benchmark and Standards Research Log

Research snapshot: 10 December 2026. Public-page captures are UX/product research, not endorsement, legal review, proof of business performance or permission to reuse third-party assets.

## Method

Official public pages were inspected with current page captures. The captured content and machine-extracted branding are treated as observations, not as verified source CSS. Machine-extracted colors and font labels can be approximate. No benchmark source code, text, profile data, images, logos, or exact page layouts were copied into Talyvane Pro.

## Benchmark observations

| Benchmark | Public patterns observed | Talyvane Pro decision |
|---|---|---|
| XO Love — https://xolove.uk/ | Main navigation separates model discovery, editorial content, FAQ, contact, membership and login. Homepage makes model browsing prominent and shows public profile cards with location and rate information. | Clear navigation and visible FAQ/contact concepts are useful. Public profile cards, locations, prices, direct-contact channels and membership mechanics are not copied or enabled in this phase. |
| Dolls & Roses — https://www.dollsandroses.com/ | Navigation groups models, destinations/cities, new arrivals and membership; direct phone/WhatsApp contact is prominent. The page includes an around-the-clock service claim. | Clear category/destination grouping informs future information architecture. No public profiles, private locations, direct WhatsApp channel or unverified 24/7 claim. |
| The Twenty Two — https://www.thetwentytwo.com/london/about/ | Separates hotel, rooms, restaurant/bar, private dining/events and membership information. The page capture also surfaced a granular cookie-preference interface. | Distinct service sections and clear navigation are useful. Consent tooling should only be added if non-essential cookies or tracking are actually deployed; no decorative consent banner. |
| Quintessentially — https://quintessentially.com/join-quintessentially/ | Membership is distinct from the service catalogue. Navigation groups travel, restaurants/nightlife, lifestyle, private events, access, FAQs, locations, member portal and contact/request-a-call. | Separate membership, services, information and contact pathways in the future public IA. No claims of global coverage, 24/7 response or membership benefits before operations exist. |
| Sienna Charles — https://siennacharles.com/ | Service taxonomy includes restaurant reservations, lifestyle, travel and event access; membership enquiry is a clear conversion route. The homepage combines editorial positioning, service discovery and founder/press credibility. | Use a clear service taxonomy and a measured private-enquiry concept. Do not claim founder credentials, press validation, vetted suppliers, exclusivity or access that Maison Privé has not earned. |

### Benchmark capture notes

- XO Love: live page content and extracted branding captured 10 Dec 2026. The page's visible menu and card information were observed; no claim is made that all profile or contact details were exhaustively audited.
- Dolls & Roses: live page content and extracted branding captured 10 Dec 2026. Its public city navigation and contact presentation were observed; its operational claims were not independently verified.
- The Twenty Two: official About page capture 10 Dec 2026. Cookie interface text was visible in the capture; the site's full cookie implementation was not audited.
- Quintessentially: official membership page capture 10 Dec 2026. Menu structure and membership/service pathways were observed.
- Sienna Charles: official homepage capture 10 Dec 2026. Services, membership enquiry and editorial content were observed. Automated branding extraction identified a dark/serif editorial direction, but extracted values are not treated as exact design specifications.

## Excluded or unverified benchmarks

- 22 Burlington: no authoritative current official page was independently verified during this phase; excluded from factual comparison.
- Tryst: search results included lookalike or ambiguous domains; no definitive official capture was used.
- AdultWork: not used as a design reference for this premium editorial foundation. Directory mechanics are outside this phase.

## Product decisions derived

1. The homepage presents a clear value proposition and a limited set of featured experiences.
2. The Services page publishes all nine founder-approved categories with plain-language descriptions.
3. The footer and approach section make adult-only participation, consent, respect and jurisdictional conditions visible.
4. Profile discovery, public locations, profile badges and media remain deferred until identity, publication consent, rights, moderation and jurisdiction checks are built.
5. No public rates, payment methods, payment logos, checkout, payment links or payment instructions are shown.
6. The private-enquiry CTA remains non-functional until the secure channel and operational review workflow exist.
7. No unsupported claims about 24/7 operations, global availability, exclusivity, membership access, vetting or verification.
8. The five original themes are implemented as semantic CSS tokens; the public shell activates Black Label only.
9. Pages remain noindex/nofollow until legal, IP, provider, safeguarding and operational release gates are approved.

## Standards and technical references

- W3C WCAG 2.2 Recommendation: https://www.w3.org/TR/WCAG22/
- Google Search Central Core Web Vitals: https://developers.google.com/search/docs/appearance/core-web-vitals
- Google Search Central robots meta tags: https://developers.google.com/search/docs/crawling-indexing/robots-meta-tag
- OWASP ASVS 5.0.0 stable release: https://asvs.owasp.org/
- OWASP Top 10:2025: https://owasp.org/projects/Top-Ten

The W3C standard defines testable accessibility criteria; Google publishes the current Core Web Vitals thresholds and crawl/indexing controls; OWASP ASVS provides verifiable application-security requirements and OWASP Top 10:2025 is the current awareness document. These standards guide engineering controls but do not certify this application.
