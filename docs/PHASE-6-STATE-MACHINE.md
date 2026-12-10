# Phase 6 — Booking State Machine

## States
- DRAFT — client-owned, not submitted.
- SUBMITTED — client has sent a private request.
- TRIAGED — concierge has reviewed and accepted it for processing.
- NEEDS_INFORMATION — concierge requested clarification; not an offer.
- OFFERED — a private offer has been sent to the selected companion.
- ACCEPTED — companion has accepted the offer; it is not yet confirmed.
- CONFIRMED — concierge completed final eligibility, availability, policy and client-acknowledgement checks.
- DECLINED — request or offer declined.
- CANCELLED — withdrawn by an authorized participant or concierge.
- EXPIRED — offer or request window expired.
- COMPLETED — concierge recorded completion after the scheduled engagement.
- DISPUTED — a participant raised a dispute or safeguarding concern.

## Authorized transitions
| From | To | Actor | Preconditions |
|---|---|---|---|
| DRAFT | SUBMITTED | CLIENT | Required fields valid; current session and CSRF |
| DRAFT | CANCELLED | CLIENT | Owner |
| SUBMITTED | TRIAGED | CONCIERGE | Scoped queue access |
| SUBMITTED | DECLINED | CONCIERGE | Reason code |
| TRIAGED | NEEDS_INFORMATION | CONCIERGE | Reason and requested fields |
| TRIAGED | OFFERED | CONCIERGE | Companion/profile eligible; availability candidate |
| TRIAGED | DECLINED | CONCIERGE | Reason code |
| NEEDS_INFORMATION | TRIAGED | CLIENT | Required clarification submitted |
| NEEDS_INFORMATION | CANCELLED | CLIENT | Owner |
| OFFERED | ACCEPTED | COMPANION | Offer belongs to companion and is unexpired |
| OFFERED | DECLINED | COMPANION | Offer belongs to companion |
| OFFERED | EXPIRED | SYSTEM / CONCIERGE | Offer expiry reached |
| ACCEPTED | CONFIRMED | CONCIERGE | Both-party acknowledgement, live eligibility, safeguarding, policy and availability reservation |
| ACCEPTED | DECLINED | CONCIERGE | Final check failed; reason code |
| ACCEPTED | EXPIRED | SYSTEM / CONCIERGE | Confirmation window elapsed |
| Active states | CANCELLED | CLIENT / COMPANION / CONCIERGE | Actor is a participant or scoped operator; reason and policy applied |
| CONFIRMED | COMPLETED | CONCIERGE | Completion review recorded |
| CONFIRMED / COMPLETED | DISPUTED | CLIENT / COMPANION / CONCIERGE | Dispute/safeguarding reason |
| DISPUTED | CANCELLED / COMPLETED | CONCIERGE | Human review and reason required |

## Confirmation gate
All must be true at confirmation time:
- client and companion accounts active;
- age and identity assurance current for both participants;
- companion profile still published and eligible;
- jurisdiction approved for the service and location;
- companion acceptance recorded and client acknowledgement recorded;
- availability atomically reserved with no overlap;
- required policy version acknowledged by each participant;
- safeguarding review clear and no active block;
- no conflicting cancellation, expiry or dispute event.

## Non-equivalences
- SUBMITTED ≠ OFFERED.
- OFFERED ≠ ACCEPTED.
- ACCEPTED ≠ CONFIRMED.
- CONFIRMED ≠ consent to intimacy or any other activity.
- COMPLETED ≠ payment settlement.
- No PAID status or payment side effect exists in Phase 6.
