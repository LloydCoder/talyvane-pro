# Phase 2 — Maison Privé Design System and Public Experience

## Purpose and scope

Phase 2 establishes the visual system, responsive public-site shell and first two public pages for the Maison Privé working brand. It does not implement profiles, authentication, enquiries, bookings, payments, admin or member portals.

## Benchmark research and original design decisions

Public benchmark review considered:
- XO Love: privacy-forward presentation and restrained companionship positioning.
- Dolls & Roses: service-category descriptions and the need for clear policy boundaries.
- The Twenty Two (official site): editorial hierarchy, hotel/club/restaurant service segmentation, concierge positioning and published decorum expectations. The separately named 22 Burlington benchmark was not independently verified in this research pass and was not used.
- Quintessentially and Sienna Charles: concierge-led personalisation, travel, dining and event experiences.
- Tryst/AdultWork directory patterns were not treated as design templates; directory mechanics and verification claims are not copied.

A similarly named search result surfaced under a lookalike domain rather than the expected Tryst domain, so it was excluded as unverified. The expected Tryst domain and AdultWork were not used as evidence in this design slice. Benchmarks inform general UX patterns only. No source code, wording, imagery, profiles, logos or protected layouts have been copied.

## Visual direction — Black Label

- Palette: near-black charcoal, warm ivory, champagne gold and muted stone.
- Display typography: system serif stack; body typography: system sans stack. No remote font dependency.
- Cinematic hero composed from original CSS gradients and geometric outlines; no unlicensed stock imagery.
- Spacious editorial rhythm, restrained motion, fine dividers, simple card geometry and clear content hierarchy.
- No public profile data, rates, payment logos, checkout, payment links or payment instructions.
- No functional enquiry CTA until the secure enquiry channel and compliance workflow are implemented.

## Theme architecture

The data-theme attribute selects semantic design tokens. Initial theme token sets are defined for Black Label, International Editorial, Modern Boutique, Private Members Club and Private Concierge. Black Label is the only theme activated by the public shell. Admin-driven theme selection and preview are later work; themes must never control business logic.

## Components

- Sticky responsive header and keyboard-accessible mobile navigation.
- Hero and editorial introduction.
- Experience cards and detailed service list.
- Three-part approach / standards section.
- Private-access information section with explicit launch boundary.
- Shared footer with adult-only, consent and discretion principles.
- Skip link, semantic landmarks, headings, accessible names and visible focus.

## Responsive behavior

- Wide desktop: three-column experience grid and full navigation.
- Tablet: two-column cards and compact header.
- Mobile: single-column cards, full-width navigation panel, 44px minimum navigation touch targets, stacked footer and reduced hero ornamentation.
- No horizontal scroll, forced smooth scrolling or scroll hijacking.

## Accessibility and motion

Target WCAG 2.2 AA. Use semantic HTML, keyboard navigation, 3px visible focus outline, skip navigation, readable line lengths, strong contrast, reduced-motion handling and progressive enhancement. When JavaScript is unavailable, navigation remains visible and content remains readable.

## Launch controls

All pages carry noindex/nofollow until the production release gate is explicitly cleared. Public services text is limited to social companionship and experience planning. All participants must be adults 18+, participation voluntary, and boundaries mutually agreed. Category labels do not imply intimacy or consent. The secure enquiry channel remains disabled until jurisdictional, safeguarding and operational checks are complete.
