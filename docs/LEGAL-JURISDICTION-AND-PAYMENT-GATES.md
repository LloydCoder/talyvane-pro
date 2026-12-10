# Legal, Jurisdiction and Payment-Provider Gates

Status: current-source issue-spotting reviewed 10 December 2026; not legal advice, a legal opinion or launch clearance.

## Core rule
Do not publish a profile, service, enquiry journey, booking workflow or payment method in a jurisdiction until the actual activity is reviewed and approved. Advertising, profile publication, introductions, referral, booking coordination, agency/management, travel, payment facilitation and the underlying service may be treated differently. A companionship label does not change the substance of actual conduct.

## Jurisdiction matrix
For each country and relevant subnational territory counsel must assess: operator registration/licensing; advertising and profile publication; introductions/referrals/booking coordination/commission; solicitation, procuring, controlling, exploitation and trafficking offences; adult age and age assurance; consent, worker autonomy, employment classification and safety; platform/advertising/consumer/intermediary rules; privacy, biometrics, identity checks and cross-border transfers; tax, AML/sanctions and payment obligations; travel/immigration/insurance; mandatory reporting; retention/deletion.

The jurisdiction engine must support not_reviewed, approved, restricted, prohibited, suspended and expired, with legal source, reviewer, effective date, review date, scope and conditions. An approval is scoped to named activities, territories, legal entity and dates; it is never a blanket global approval.

## Nigeria — privacy and data governance
The Nigeria Data Protection Act 2023 applies to processing within its material and territorial scope, including processing by a controller/processor operating in Nigeria and specified processing of personal data of data subjects in Nigeria. The NDPC's 2025 General Application and Implementation Directive (GAID) sets out principles including fairness/lawfulness/transparency, purpose limitation, minimisation, storage limitation, accuracy, confidentiality/integrity/availability, accountability and duty of care. It describes lawful bases, consent records and withdrawal, DPIAs, processor agreements, data-subject rights, breach notification, cross-border transfer and controller/processor obligations. The applicability of major-importance designation, registration, audit returns and DPO requirements depends on facts and current NDPC rules; do not assume all duties apply identically to every small operator.

Product implications: maintain a processing inventory; document purpose and lawful basis per field/use; build consent capture and withdrawal where consent is relied on; make privacy notices accessible; support access, rectification, portability and erasure workflows; assess DPIA before high-risk identity, age, sensitive-data or location processing; assess cross-border transfers and processor contracts; define breach response and retention schedules. Legal/DPO review must determine precise obligations before launch.

Official sources:
- Nigeria Data Protection Act 2023: https://ndpc.gov.ng/wp-content/uploads/2024/03/Nigeria_Data_Protection_Act_2023.pdf
- NDPC NDP Act-GAID 2025: https://ndpc.gov.ng/wp-content/uploads/2025/07/NDP-ACT-GAID-2025-MARCH-20TH.pdf

## United Kingdom — preliminary criminal-law issue spotting
The Sexual Offences Act 2003 includes offences concerning causing/inciting prostitution for gain and controlling activities relating to prostitution for gain; its definition and territorial application require careful analysis. Whether a platform's conduct falls within any offence depends on actual services, control, benefit, facts and applicable territorial rules. Do not infer that a companionship-only description resolves classification. Specialist UK advice is required before UK-directed profiles, introductions, agency coordination, bookings or services.

Official source: https://www.legislation.gov.uk/ukpga/2003/42

## European Union — platform and data issue spotting
The Digital Services Act Article 30 imposes trader-traceability duties on providers of online platforms that allow consumers to conclude distance contracts with traders, subject to the provision's scope and exceptions. Whether this platform is such a service, whether users qualify as traders, and which other DSA duties apply requires EU counsel. GDPR and member-state rules may also apply.

Official source: https://eur-lex.europa.eu/eli/reg/2022/2065/oj/eng

## Payment-provider gate
Provider policy is separate from legality. A lawful activity may still be prohibited by processors, acquirers, card networks or banking partners.
- Stripe's current published FAQ says it cannot currently work with businesses that sell or offer adult content or services, and expressly lists escort services among sexually related services. Treat Stripe as unavailable for the proposed model unless Stripe itself gives explicit written approval for the exact legal entity, activity and territory.
- PayPal's published US Acceptable Use Policy prohibits certain sexually oriented materials or services and separately identifies mature-audience content/services and online dating among categories that may be restricted or require pre-approval. This is a US policy page; it is not proof of global policy or eligibility. Obtain written, jurisdiction-specific approval before use.
- Zelle, cards, bank transfer, crypto wallets and other methods each require independent provider, banking, sanctions, consumer-protection and jurisdiction review. Crypto does not bypass law, AML/sanctions, consumer protection or platform policy.
- Never misdescribe the business, route transactions through another merchant, split transactions to evade controls or display an unapproved provider logo.

For each provider retain legal entity, merchant descriptor, countries, full disclosure of business model and services, written approval, applicable policy version/date, permitted features, prohibited categories, reserve/chargeback/refund terms and reapproval triggers. If written approval is absent, the integration and logo remain disabled.

Official sources:
- Stripe restricted-business FAQ: https://support.stripe.com/questions/prohibited-and-restricted-businesses-list-faqs
- PayPal US Acceptable Use Policy: https://www.paypal.com/us/legalhub/acceptableuse-full

## Public display
No rates, deposits, fees, public payment instructions, QR codes, wallet addresses, account numbers, checkout or payment links. Footer may show only official provider logos approved for the exact model and territory. Wording: “Payment arrangements and instructions are provided privately by our administration team upon request.” Policy must not imply universal availability.

## Launch blockers
No launch country; unclear operating classification; no counsel-approved service matrix; inadequate adult-only/safeguarding model; no privacy/DPIA/processor review; provider approval absent; any coercion, trafficking, underage risk or non-consensual imagery. Fail closed. Unreviewed or expired jurisdiction/service approvals cannot be published, searched, enquired about, booked or paid for.
