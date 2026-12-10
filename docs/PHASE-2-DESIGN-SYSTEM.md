# Phase 2 — Maison Privé Design System and Public Experience

## Status and purpose

Phase 2 delivers the first public-facing design system and responsive frontend foundation for the Maison Privé working brand. It is an independently authored implementation for a premium, adult-only companionship and lifestyle platform. The intended audience is an adult visitor evaluating the service categories and the platform's standards before any private contact channel is made available.

This phase is a complete design-system and public-shell milestone, not the complete public website. Profile discovery, destinations, CMS, multilingual publishing, enquiry forms, account access, booking and operational workflows remain later product work.

## Goals

- Establish a distinctive, maintainable Black Label visual system.
- Define semantic design tokens for five original themes.
- Build a reusable PHP-rendered page shell and responsive public pages.
- Publish all nine approved experience categories in accessible text.
- Communicate adult-only participation, autonomy, mutual consent and jurisdictional boundaries.
- Keep the frontend safe to publish as a noindex preview without exposing private operations or payment instructions.
- Keep the production runtime native PHP with first-party CSS and JavaScript; no Node, Composer, CDN or remote font dependency is introduced.

## Non-goals and anti-goals

- No profiles, companion photographs, user-generated content, public availability, reviews or identity badges.
- No public prices, rates, deposits, fees, payment provider logos, checkout, payment links or payment instructions.
- No working enquiry form or public messaging endpoint until jurisdictional, safeguarding and operations controls exist.
- No admin theme selector; the five themes are design-token sets, not yet an admin feature.
- No inherited V-Prive source, content, profiles, database, images or other assets.
- No claims of 24/7 coverage, global availability, exclusive access, verification or service guarantees.
- No copied competitor code, copy, images, logos or exact layouts.
- No scroll hijacking, autoplay media, inaccessible animation or forced smooth scrolling.

## Benchmark research and design decisions

Research covered XO Love, Dolls & Roses, The Twenty Two, Quintessentially and Sienna Charles. The research log records observed navigation, service taxonomy and policy presentation. The resulting decisions are original:
- use clear experience names and short descriptions rather than opaque directory labels;
- separate service discovery from membership and private-contact concepts;
- make standards, boundaries and consent visible without implying that a booking guarantees any particular conduct;
- keep profile and media publication out of scope until consent, ownership, moderation and jurisdiction controls are implemented;
- keep the public page calm and editorial, with restrained motion and generous spacing;
- do not copy public pricing, direct contact or 24/7 claims observed on benchmark sites.

## Black Label visual direction

- Near-black charcoal, warm ivory, champagne gold and muted stone.
- System serif display stack with a modern system sans-serif body stack.
- Original CSS gradient and geometric hero artwork; no stock imagery or unlicensed assets.
- Editorial typography, generous whitespace, fine dividers, restrained card geometry and clear page hierarchy.
- Responsive header, editorial introduction, experience collection, standards section, private-access boundary and shared footer.

## Theme architecture

The root `data-theme` attribute selects semantic tokens for:
1. Black Label — default dark charcoal and champagne.
2. International Editorial — warm light editorial palette.
3. Modern Boutique — slate and warm neutral palette.
4. Private Members Club — deep green and brass palette.
5. Private Concierge — deep blue and champagne palette.

All five token sets provide page, section, editorial, muted-text, accent, footer, button, focus and hero roles. Automated contrast tests verify key text and control pairs. Black Label is the only theme selected by the public shell. Admin selection, preview, persistence and theme scheduling are not implemented in Phase 2.

Theme tokens are presentation-only. A theme must never alter identity, permissions, profile visibility, consent, bookings, payments, compliance or any business data.

## Implemented components

- Shared PHP page renderer with an allow-listed view registry and escaped metadata.
- Shared header, accessible navigation toggle, skip link, main landmark and footer.
- Responsive homepage with editorial hero, introduction, six featured experience cards, standards and private-access boundary.
- Services page with all nine approved service categories and explanatory copy.
- Branded 404 page.
- Buttons, eyebrow labels, editorial headings, experience cards, service rows and reusable layout primitives.
- Deferred first-party JavaScript for navigation, sticky-header state and progressive reveal.
- Responsive CSS breakpoints for desktop, tablet and mobile.
- Open Graph title/description metadata and unique page titles/descriptions.
- Noindex/nofollow on all rendered pages until a separate launch approval.

## Accessibility and responsive behavior

Target WCAG 2.2 Level AA. The implementation includes semantic landmarks, a skip link, visible focus, keyboard-operable navigation, Escape-to-close with focus restoration, a 44 CSS-pixel mobile navigation line-box target, reduced-motion support and a no-JavaScript fallback. The layout is designed to reflow at 320 CSS pixels. Automated color-contrast tests cover the principal semantic token pairs in all five themes.

This is not a conformance certification. Screen-reader testing, manual keyboard review, zoom/reflow testing, browser accessibility scans and real-device testing remain release tasks.

## Performance and SEO

- First-party CSS and a small deferred script; no remote fonts or third-party front-end dependencies.
- CSS-based artwork avoids a hero image download and layout shift.
- Content is server-rendered as HTML; essential content and navigation do not depend on JavaScript.
- Page titles and descriptions are unique; preview pages remain noindex/nofollow.
- No structured data is emitted for services, profiles, prices or availability.
- Core Web Vitals targets use Google's current "good" thresholds at the 75th percentile: LCP ≤ 2.5s, INP ≤ 200ms and CLS ≤ 0.1. These are targets, not measured results.

## Security and release boundaries

- Only allow-listed view names can be rendered.
- Page metadata is escaped before output.
- No private data, credentials, identity evidence, user uploads or payment configuration are rendered.
- The public site has no form endpoint or data collection workflow.
- The application remains behind existing Phase 1 security headers and Apache access rules.
- The preview remains noindex until legal, IP, provider, safeguarding, hosting and operational launch gates are cleared.

## Acceptance

Phase 2 is complete when:
- the homepage, services page and 404 page render through the shared PHP shell;
- all nine categories are present, with no public prices or payment instructions;
- all five semantic theme token sets pass automated contrast checks for the tested pairs;
- navigation is usable with keyboard and touch, including Escape and focus restoration;
- reduced-motion and no-JavaScript behavior remain usable;
- PHP lint, unit/integration tests, MySQL integration, HTTP smoke tests and security scans pass in GitHub Actions on PHP 8.5 and 8.6;
- documentation records observed benchmark patterns, measured checks and outstanding manual validation.
