# Phase 6 — Implemented Booking State Machine

## States

DRAFT, SUBMITTED, TRIAGED, NEEDS_INFORMATION, OFFERED, ACCEPTED, CONFIRMED, DECLINED, CANCELLED, EXPIRED, COMPLETED and DISPUTED.

No PAID, PAYMENT_PENDING or CHECKOUT state exists.

## Lifecycle

| From | To | Actor | Preconditions |
|---|---|---|---|
| DRAFT | SUBMITTED | CLIENT | Own draft, authenticated session, CSRF and valid request |
| DRAFT | CANCELLED | CLIENT | Own draft and reason code |
| SUBMITTED | TRIAGED | CONCIERGE | Scoped queue access |
| SUBMITTED | DECLINED | CONCIERGE | Reason code |
| TRIAGED | NEEDS_INFORMATION | CONCIERGE | Reason code and requested clarification |
| TRIAGED | OFFERED | CONCIERGE | Assigned operator, eligible selected companion and valid offer |
| TRIAGED | DECLINED | CONCIERGE | Reason code |
| NEEDS_INFORMATION | TRIAGED | CLIENT | Encrypted clarification submitted with idempotency |
| OFFERED | ACCEPTED | COMPANION | Selected companion owns the profile and offer is live |
| OFFERED | DECLINED | COMPANION | Selected companion and reason code |
| OFFERED / ACCEPTED | EXPIRED | SYSTEM | Expiry reached |
| ACCEPTED | CONFIRMED | CONCIERGE | Atomic final eligibility, jurisdiction, acknowledgement, safeguarding and availability gates |
| CONFIRMED | DISPUTED | SAFETY | MFA-gated BLOCKED/ESCALATE review |
| CONFIRMED / COMPLETED | DISPUTED | CLIENT / COMPANION | Participant owns the booking and supplies reason code |
| CONFIRMED / COMPLETED | DISPUTED | CONCIERGE | Assigned operator and reason code |
| DRAFT / SUBMITTED / TRIAGED / NEEDS_INFORMATION / OFFERED / ACCEPTED / CONFIRMED / DISPUTED | CANCELLED | CLIENT / CONCIERGE | Appropriate ownership/assignment and reason code |
| ACCEPTED / CONFIRMED | CANCELLED | COMPANION | Selected companion and reason code |
| CONFIRMED | COMPLETED | CONCIERGE | Current independent safeguarding clearance and completion review |
| DISPUTED | CANCELLED | CONCIERGE | Assigned operator and reason code |
| DISPUTED | COMPLETED | CONCIERGE | No prior completion, current independent safeguarding clearance and explicit DISPUTE_RESOLVED reason |

A post-completion dispute cannot be completed a second time. The concierge portal identifies it as a post-completion dispute and does not show a second-completion action.

## Confirmation gates

At confirmation time the coordinator revalidates:
- both accounts active and verified;
- current age and identity assurance for both participants;
- companion profile remains published, consented and eligible;
- service and jurisdiction are approved and match the booking;
- companion offer acceptance is current;
- both participants acknowledged the current booking policy;
- a valid availability hold is reserved without overlap;
- current safeguarding review is CLEARED;
- no conflicting cancellation, expiry or dispute transition exists.

The booking and hold are confirmed in one transaction. Direct repository transitions cannot bypass this coordinator.

## Consent separation

Booking acceptance, policy acknowledgement and activity-specific consent are separate records. Activity-specific consent requires a confirmed booking, an actual participant, an explicitly configured activity code and policy version. Withdrawal is recorded as a new event. Booking status never implies consent to any activity.

## Safeguarding escalation

A BLOCKED/ESCALATE decision on a confirmed booking moves it to DISPUTED and enqueues generic participant status notices plus generic independent-review notifications. The reviewer who made the BLOCKED/ESCALATE decision cannot clear it. A different authorized MFA-authenticated reviewer must record a current CLEARED decision before a concierge may complete the disputed booking. An accepted but not confirmed booking remains ACCEPTED; confirmation remains blocked until a current CLEARED review exists.
