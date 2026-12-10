# Master Product Requirements Baseline

Product: Maison Privé. Engineering repository: Talyvane Pro. Status: founder-review baseline.

## Principles
Premium, discreet and international; lawful adult-only services; voluntary participation and consent; no public prices/rates/deposits/fees/checkout/payment links; commercial details shared privately by authorised staff after eligibility review; companion autonomy and safety; jurisdiction and provider eligibility enforced in software; theme changes cannot alter business data or permissions; founder ownership of original work; cPanel-first PHP/MySQL modular monolith.

## Interfaces
1. Public website.
2. Super Admin.
3. Companion portal.
4. Client/member portal.
5. Agency/operations portal.

All interfaces use central identity, permission, audit and policy services.

## Public website
Editorial homepage, curated collection, destinations, profile discovery, services, private enquiry, About, Contact, FAQ, Privacy, Terms, Client Guidelines, Payment Policy, Safety/Reporting and Accessibility pages. Public APIs and SEO metadata must follow the same no-price and privacy rules as rendered pages.

## Services & Experiences
Nine categories: Dinner Dates & Fine Dining; Travel Companionship; VIP Events & Social Occasions; Extended Bookings; Date-to-Date Companionship; Personal & Local Guide Services; Birthday & Special Celebrations; Private & VIP Experiences; Customized Requests. Each service supports translations, publication state, rights-cleared media, jurisdiction eligibility, enquiry routing, display order and SEO. Companion/category associations require companion consent and actual availability. Copy must not imply sexual services, guaranteed access or consent beyond lawful stated scope.

## Profiles and media
Adult verification, identity verification, profile ownership and image publication permission are separate states. Public visibility requires current written publication consent, active media rights, moderation and jurisdiction approval. Every asset records owner/source, permission scope, allowed channels, expiry, withdrawal and processing history. Withdrawal propagates to caches, feeds and derivatives. Identity evidence and precise private locations are never public.

## Enquiry and booking lifecycle
Discovery → private enquiry → jurisdiction/service check → staff review → availability check → private quotation/terms → companion accepts or declines → client confirmation → any lawful approved payment step → coordination → completion/cancellation → support/dispute → retention/audit. Enquiry is not a booking; availability is not confirmed until written confirmation. Companion may decline or withdraw without retaliation. Travel requires separate itinerary and safety review.

## Portals
Client portal: saved profiles, enquiry history, permitted messaging, membership, notifications, security sessions, privacy requests, disputes and account closure.
Companion portal: profile/media, rights and consent, verification status, availability, enquiries, accept/decline, safety reporting, privacy, login history, notifications, pause and deletion.
No public invasive ratings or penalties for declining.

## Super Admin
Overview; Website & Themes; Profiles & Media; Verification Centre; Clients & Members; Bookings & Enquiries; Concierge Operations; Agencies & Staff; Compliance & Safeguarding; Finance & Payments; Marketing & SEO; Communications; Reports & Analytics; Security Centre; System Management; Services Manager; Homepage Collections/Badges. Granular RBAC and object-level authorization; MFA; step-up authentication; two-person approval for high-impact actions; tamper-evident audit. Support access, if any, must be time-limited, reason-coded and audited.

## Homepage badges
Configurable badges: NEW, VIP, EXCLUSIVE, VERIFIED, AVAILABLE, FEATURED, PREMIUM, PRIVATE, EDITOR'S PICK, TRAVELLING. Definitions, colour, icon, position, priority, duration, scope and assignment are configurable. VERIFIED and AVAILABLE are evidence-driven. Collections include New Arrivals, VIP Collection, Featured Profiles and Travelling Companions.

## Payment/commercial
No public rates, instructions, payment links or checkout. Logos appear only after written provider and legal approval for exact entity, service, account and jurisdiction. Never store card data or CVV. Private quotations, receipts, refunds and reconciliation are restricted and audited. Crypto, cards, bank transfer, Zelle and PayPal are not presumed eligible.

## Privacy and safeguarding
Data minimisation, purpose limitation, lawful basis, notices, retention, rights requests, processor contracts and DPIA where required. Confidential safety reports, emergency escalation, complaints, exploitation/trafficking escalation, non-retaliation, staff training and voluntary suspension/removal. No disclosure of complainant identity or sensitive cases.

## CMS, internationalisation and SEO
Versioned draft/review/approved/published content. Translation review before publication; no unreviewed machine translation for legal/service content. Localized URLs and hreflang only where translations are complete. Structured data must not expose prices or unsupported service claims.

## Design/accessibility
Black Label: charcoal/black, champagne gold, ivory; editorial serif and modern sans. Additional original themes: International Editorial, Modern Boutique, Private Members Club, Private Concierge. Responsive desktop/tablet/mobile, keyboard navigation, visible focus, semantic forms, reduced motion and WCAG 2.2 AA target. No scroll hijacking, inaccessible animation, CLS or heavy 3D. Themes are separate from core logic.

## Deployment
Native PHP + MySQL/MariaDB modular monolith; Apache/cPanel shared hosting; no mandatory Node, Docker, Redis, AWS or VPS. One unified database. Versioned migrations are canonical; consolidated SQL is reproducibly generated. Fresh install, safe upgrade, backup verification and rollback required. Use a currently supported PHP branch at release.

## Acceptance
A feature is complete only when implementation exists, positive and negative automated tests pass, object authorization is verified, privacy/audit effects are checked, keyboard/mobile behaviour is reviewed, migration and rollback are tested, cPanel deployment is exercised and evidence is documented. A dashboard link is not proof of functionality.
