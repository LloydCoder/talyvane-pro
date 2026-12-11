# Phase 7 — Payment Policy and Private Manual Payment Coordination

**Status:** Discovery and implementation charter opened 11 December 2026. No payment methods are enabled by this charter.

## Objective

Implement the founder-approved payment presentation and private manual instruction workflow while preserving the existing cPanel-first PHP/MySQL architecture. This phase is not a payment gateway or checkout integration.

## User requirements

1. Every public frontend page footer must show a Payment Methods & Policy section.
2. Payment marks/logos are displayed only for methods that have explicit written provider approval and administrator activation for the exact legal entity, business model and jurisdiction.
3. Candidate methods are supported cryptocurrency/digital wallets, eligible debit/credit cards, bank transfer, Zelle where available, and verified PayPal accounts. These are candidates, not universally accepted methods.
4. Payment details are private. Only an authorized administrator may send the actual payment instructions to the client for a specific booking.
5. Clients must confirm the method before initiating a transaction, retain the transaction receipt and verify details through official communication channels.
6. Eligible advance reservations require at least a 50% deposit to secure the reservation. The remaining 50% is due after the scheduled appointment and completion of the agreed service. The agreed terms must state deposit, cancellation, rescheduling and refund treatment before payment.
7. No public rates, public account numbers, wallet addresses, QR codes, payment links or checkout.

## Workstreams

### 7.1 Public policy and footer

- Add the Payment Methods & Policy content to all public frontend pages through the shared layout.
- Render only approved, jurisdiction-scoped method marks.
- Keep all methods hidden by default until approval evidence is recorded.
- Explain that arrangements and instructions are provided privately by administration.
- Preserve responsive, accessible design and noindex preview behavior.

### 7.2 Method approval registry

- Store method/provider, jurisdiction, legal entity, business/activity scope, approval evidence reference, policy version, effective/expiry dates, reviewer and activation state.
- Require explicit MFA-gated administrator approval to activate or suspend a method.
- Fail closed on missing, expired, withdrawn or mismatched approvals.
- Never infer that Stripe, PayPal, Zelle, card networks, banks or crypto providers accept the business model.

### 7.3 Private payment instructions

- Admin-only issuance against an eligible booking with agreed private terms.
- Encrypt instruction payloads at rest using the existing versioned encryption patterns; use strict field allow-lists and audited reads.
- Send a generic notification only. The actual details are retrieved through an authenticated, recipient-bound, expiring portal view.
- Support revoke, expire, reissue and access auditing.
- Never expose instruction details in public pages, generic email, analytics, logs or unrelated API projections.

### 7.4 Reservation terms and manual verification

- Record privately agreed amount, deposit amount, due conditions, currency and the applicable policy version.
- Enforce the minimum 50% deposit rule only for eligible advance-reservation cases; do not publish prices.
- Provide client acknowledgement of method and terms before instruction issuance.
- Provide a manual receipt-submission/reference workflow and MFA-gated administrative verification. A payment is not treated as received until an authorized administrator records verification.
- Record cancellation, rescheduling and refund decisions with reason codes and audit history.

## Security invariants

- No checkout, card data storage, processor API, crypto signing, wallet custody, automated transfer, payment capture or automated refund.
- Payment instructions are never available to public visitors, other clients, companions without a legitimate scoped need, or unassigned staff.
- Administrator actions require MFA, CSRF, same-origin validation, object-level authorization and append-only audit events.
- Payment data is encrypted, minimized, access logged and subject to a separately approved retention schedule.
- No provider mark or method is enabled without written approval for the exact legal entity, service and territory.

## External release gates

Legal classification, approved jurisdiction/activity matrix, provider written approvals, payment policy sign-off, privacy/DPIA and retention review, safeguarding sign-off, and live cPanel/backup/monitoring verification remain human or operational requirements. Existing `docs/LEGAL-JURISDICTION-AND-PAYMENT-GATES.md` is authoritative.

## Definition of done

- Shared footer displays the policy on all public pages.
- Approved provider marks are controlled by a tested fail-closed registry.
- Admin-only instruction issuance, recipient-only retrieval, revocation and expiry work end to end.
- Deposit terms, acknowledgements, receipt submission and manual verification are auditable.
- Authorization, MFA, encryption, privacy, CSRF, idempotency, expiry, concurrency and accessibility tests pass on PHP 8.5 and 8.6.
- Security Analysis passes.
- No payment processor, checkout or automated payment movement is enabled.

## Phase boundary

Phase 6 is complete and merged. Phase 7 begins with this charter. Implementation must preserve the no-public-payment-details and no-unapproved-provider constraints.
