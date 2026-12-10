# Phase 6 — Threat Model

## Assets
Private enquiries; client and companion identities; availability; meeting arrangements; booking status; consent records; concierge notes; audit history; notification destinations.

## Trust boundaries
Client browser, companion portal, concierge/admin workspace, PHP application, MySQL, private encrypted storage, notification outbox/provider and deployment host.

## Threats and controls
| Threat | Required control |
|---|---|
| IDOR across client/companion/booking records | Object-level ownership and scoped permission checks on every read/write; negative integration tests |
| Unauthorized state changes | Central state machine; role-specific transition matrix; deny-by-default |
| Booking without valid age/identity or jurisdiction | Revalidate both participants and profile eligibility at submit, offer, accept and confirm |
| Double booking / race conditions | Transactional availability holds, row locking or unique exclusion model, idempotency keys, concurrent integration tests |
| Fake acceptance or replayed requests | CSRF, session assurance, idempotency, signed event provenance, append-only transition events |
| Consent conflation | Separate booking acceptance, policy acknowledgement and activity-specific consent; no state implies intimacy consent |
| Sensitive data leakage | Encrypt precise meeting details and private contact data; explicit DTO allow-lists; redact logs and notifications |
| Concierge insider abuse | Scoped roles, MFA, reason codes, access audit, dual approval for high-impact actions |
| Enumeration of clients or bookings | Opaque IDs, generic errors, pagination caps, rate limits, no public lookup |
| Notification leakage | Minimal content, no addresses/itineraries/identity details, outbox idempotency |
| Retention violations | Purpose-bound fields, documented retention periods, legal hold and erasure hooks |
| Public exposure | Separate booking feature flag; no booking fields in Phase 5 public projections; no public route |
| Abuse or safeguarding incident | Report/escalation path, immediate cancellation/hold, immutable audit trail and trained human review |

## Hard constraints
- All participants must be adults; no under-18 accounts or bookings.
- A booking is not consent to intimacy or any other activity.
- No payments, pricing, deposits, checkout or payment credentials in this phase.
- Exact addresses and itinerary details are never public and are encrypted at rest.
- No automated matching or acceptance.
- Fail closed if a required eligibility, consent, availability or safeguarding check is unavailable.
