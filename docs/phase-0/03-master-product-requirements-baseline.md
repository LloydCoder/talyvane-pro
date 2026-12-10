# Master Product Requirements — Baseline v0.1

**Project:** Talyvane Pro  
**Working customer-facing brand:** Maison Privé  
**Status:** Discovery baseline; requirements subject to legal, operational and owner sign-off

## 1. Product vision

Build a premium, international, privacy-conscious platform for lawful adult companionship and lifestyle experiences. It combines a polished public discovery experience with private introductions, concierge operations, client and companion self-service, agency operations and a governed Super Admin system.

The product is not merely a brochure site or static profile directory. It must support the operational lifecycle behind published profiles, private enquiries, eligibility checks, consent, availability, safeguarding, client communications and auditability.

## 2. Target audiences and interfaces

1. **Public visitor:** discovers the brand, eligible services, destinations and public profiles; submits a private enquiry.
2. **Client/member:** manages account, saved profiles, enquiries, permitted messages, membership information, privacy requests and security settings.
3. **Companion:** controls profile/media permissions, availability, enquiries, eligible booking decisions, safety reports, privacy and account access.
4. **Agency/operations staff:** manages assigned profiles, enquiries, scheduling, client communications and operational tasks within role permissions.
5. **Super Admin:** governs the platform, users, content, permissions, legal gates, safeguarding, security, reporting and configuration.
6. **Auditor/compliance reviewer:** receives limited, logged access to the records necessary for approved review.

## 3. Public website

Required public areas:
- Homepage with premium editorial hero, curated featured profiles, service categories, verified destinations, private-introduction pathway and clear process/privacy messaging.
- Profile directory with search, primary filters and accessible advanced filters.
- Individual profile pages with rights-cleared galleries, approved biography/attributes, service categories, verified availability status and private enquiry CTA.
- Services & Experiences page with nine owner-defined categories.
- Destination/city discovery based only on verified service coverage.
- Private enquiry, contact concierge and membership-information routes.
- About, FAQ, client guidelines, privacy notice, terms, safeguarding/contact information and payment-method policy.
- Language selection only for reviewed translations; no unreviewed machine translation represented as approved legal or service copy.

Public prices, rates, fees, deposits, payment instructions, payment links, wallet addresses, QR codes, card collection or numeric membership amounts are prohibited across public pages, profile cards, API output, structured data, metadata, feeds and search indexes.

## 4. Services & Experiences — nine categories

1. Dinner Dates & Fine Dining.
2. Travel Companionship.
3. VIP Events & Social Occasions.
4. Extended Bookings.
5. Date-to-Date Companionship.
6. Personal & Local Guide Services.
7. Birthday & Special Celebrations.
8. Private & VIP Experiences.
9. Customized Requests.

The public descriptions must be written originally, describe lawful companionship/lifestyle coordination only, avoid guarantees and avoid implying intimate activity. Every category is subject to jurisdiction eligibility, adult participation, companion choice, availability and mutual consent.

The Services Manager must support create/edit/publish/unpublish/archive, translations, media rights, ordering, visibility, jurisdiction restrictions, SEO, enquiry routing and analytics. Companion-to-service associations require companion approval and actual service eligibility.

## 5. Enquiry, booking and concierge lifecycle

A request is not a confirmed booking. The expected workflow is:

1. Visitor selects a service/profile/destination and submits a private enquiry.
2. System validates the request, records required privacy notice/policy version and issues a non-sensitive receipt.
3. Eligibility engine checks jurisdiction, permitted service scope, adult/identity status and applicable restrictions.
4. Operations reviews the request and confirms whether it can proceed.
5. Companion receives the request through an approved private channel and may accept, decline or ask for clarification without penalty.
6. Availability, boundaries, logistics and any lawful commercial terms are confirmed in writing.
7. Booking is created only after the required independent confirmations.
8. Any payment arrangements are shared privately only after legal/provider approval and confirmation of the correct recipient/method.
9. Changes, cancellation, rescheduling, completion, disputes and safety incidents are recorded with appropriate access controls.
10. Retention/deletion follows an approved jurisdictional schedule.

A booking, deposit, membership or enquiry never implies consent to intimate activity or any other service. Consent is specific, voluntary, ongoing and may be withdrawn at any time.

## 6. Client Guidelines and booking policies

The public guidelines should cover:
- Respectful communication and clear planning.
- Screening only when necessary, proportionate and lawful; explain what is collected, why, who can access it and retention.
- Availability is not guaranteed until written confirmation.
- Advance reservations and any deposit terms must be disclosed privately before payment and reviewed against local law.
- Cancellation/rescheduling/refund terms must be clear, fair and jurisdictionally valid.
- Privacy, confidentiality, professional conduct and boundaries.
- Every participant may decline or discontinue at any time.
- Adult-only participation and no presumption of intimate activity.

The historical 50% deposit proposal is not a universal default. It remains subject to legal review, business approval and provider approval before activation in any jurisdiction.

## 7. Portals and Super Admin

### Client portal
- Account/profile and security settings.
- Saved profiles and recently viewed items.
- Enquiry/booking history and status.
- Secure, permitted messaging.
- Membership information and status.
- Privacy export/correction/deletion requests.
- Dispute/support channel and notification preferences.

### Companion portal
- Profile and approved public attributes.
- Media rights, publication scopes and withdrawal controls.
- Identity/adult verification status without exposing raw evidence broadly.
- Availability calendar and travel preferences.
- Enquiry and booking decisions.
- Confidential safety/incident reporting.
- Security/login history, privacy settings, pause and deletion controls.

### Agency/operations portal
- Assigned profiles, enquiries and bookings.
- Scheduling and conflict checks.
- Staff tasks and client communications.
- Restricted case management and operational reporting.

### Super Admin areas
- Overview and operational alerts.
- Website, themes, templates and page builder.
- Profiles, media and rights.
- Verification centre.
- Clients, members and agencies.
- Enquiries, bookings and concierge.
- Services and destinations.
- Compliance, legal eligibility and safeguarding.
- Finance/payment configuration (provider-approved methods only).
- Marketing, SEO, communications and analytics.
- Security centre, users, roles, audit logs, system health, backup and recovery.

Sensitive operations require least privilege, re-authentication and two-person approval where appropriate. Staff access to identity evidence, safety cases, private media and financial records must be purpose-limited and audited.

## 8. Profile, verification and media publication gates

A profile is not publishable solely because an admin imported it or uploaded a photograph. Publication requires:
- Verified adult status through a proportionate, lawful method.
- Identity verification appropriate to the jurisdiction and risk.
- Companion's written and current consent to the exact publication scope.
- Separate media/image release with permitted channels, territory and expiry.
- Approved profile content and ownership/permission for every image.
- Current availability and verified destination coverage.
- Safeguarding review and no active withdrawal/takedown restriction.

Identity evidence and raw documents belong in private, restricted storage, never public URLs or ordinary profile records. Companions must be able to withdraw image permissions and request profile suspension/removal.

## 9. Privacy, safety and compliance

- Data minimisation and purpose limitation.
- Clear notices, consent history and policy versioning.
- Role-limited access, MFA, audit and access reviews.
- Configurable, legally approved retention; no arbitrary deletion or indefinite retention.
- Access/correction/export/deletion request handling.
- Incident/breach response and international transfer review.
- Confidential safety reporting and emergency escalation.
- Anti-coercion, anti-trafficking and exploitation safeguards.
- Non-retaliation and the right to refuse or leave an arrangement.
- Jurisdiction-level feature and service restrictions.
- No public reviews/ratings that expose or pressure companions without a separately approved safety model.

## 10. Payments and commercial policy

- Public-facing pages show no prices, rates, fees, deposits or amounts.
- No public checkout or payment links.
- Commercial details and instructions are private and sent only by authorised staff through verified official channels.
- Candidate methods: cryptocurrency/digital wallets, eligible debit/credit cards, bank transfer, Zelle where available and verified PayPal accounts.
- A method is enabled only after legal review and written confirmation that the provider accepts the exact business model and jurisdictions.
- Never collect raw card numbers, CVV, wallet seed phrases, passwords or unnecessary financial credentials.
- Store only minimum transaction references, statuses and reconciliation evidence where processing is lawful.
- Payment method logos are official, current assets and shown only for approved methods/countries.
- Keep provider-specific payment adapters isolated; do not imply support before successful sandbox and live underwriting approval.

## 11. Design principles

- Flagship Black Label direction: charcoal/black, champagne gold and ivory; editorial serif paired with modern sans.
- Additional original themes: International Editorial, Modern Boutique, Private Members Club and Private Concierge.
- Premium spacing and restrained motion; cinematic but performant.
- Responsive design is planned deliberately for mobile, not merely scaled down.
- Sticky header may transition from transparent to solid; subtle reveal/parallax only where useful.
- Respect reduced-motion preferences, keyboard operation and WCAG 2.2 AA as the target.
- No scroll hijacking, forced motion or heavy visual libraries without clear value.
- Theme switching must not change core business data, permissions, booking logic, SEO or policy state.

## 12. Technical constraints and architecture baseline

- Native PHP, PDO, MySQL/MariaDB, HTML, CSS and JavaScript.
- Apache/cPanel shared hosting as the primary deployment target.
- Modular monolith; no mandatory Node, Docker, Redis, AWS or VPS.
- One unified database, not disconnected module databases.
- Versioned migrations are authoritative; consolidated `database.sql` is reproducibly generated from approved migrations and seeds.
- Fresh install and upgrade paths must be separate and safe.
- Private storage outside document root where possible.
- Secure installer, upgrade/rollback, backup/restore, environment checker and documentation.
- Optional integrations must fail closed and remain disabled until configured and approved.

## 13. Non-functional requirements

- Security: OWASP Top 10:2025 threat coverage and ASVS 5.0 verification plan; no claim of conformance without evidence.
- Access control: object-level authorization, RBAC, CSRF, session hardening, MFA and audit.
- Data: encrypted secrets, minimised PII, private media, validated uploads, backup confidentiality.
- Reliability: transaction boundaries, idempotent workers, bounded retries, observable failures and tested restoration.
- Performance: image optimisation, lazy loading, caching that respects private/locale state, measured Core Web Vitals.
- Accessibility: semantic HTML, focus management, labels/errors, keyboard and screen-reader tests.
- Compatibility: supported PHP versions and actual shared-host constraints documented.
- Maintainability: tests, changelog, architecture decision records, SBOM and reproducible release.
- Internationalisation: locale-aware content and dates, reviewed translations, no invented service availability.

## 14. Out of scope until separately approved

- Public prices, public payments and public checkout.
- Automated booking confirmation without human/companion approval.
- Unverified countries, cities, profiles or availability.
- Importing the original repository's code, schema, data or media without cleared rights.
- Any service or transaction that is unlawful or not accepted by payment providers.
- Publishing private identity, contact, location or safety information.
- Multi-tenancy until isolation requirements are designed and tested.
