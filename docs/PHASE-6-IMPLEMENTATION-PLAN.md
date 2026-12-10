# Phase 6 — Private Booking Requests and Concierge Operations

## Objective
Implement a private, auditable booking-request workflow and concierge operations layer. Phase 6 consumes the merged Phase 3 identity controls, Phase 4 profile eligibility and Phase 5 public discovery; it does not expose public booking or payment flows.

## Design principles
- A request is not a booking; an offer is not acceptance; companion acceptance is not confirmation.
- Confirmation requires both sides' acknowledgements, live eligibility, approved jurisdiction, safeguarding clearance, a reserved availability window and a recorded policy acknowledgement.
- A confirmed booking is not consent to intimacy or any other activity. Consent remains specific, ongoing and withdrawable.
- No automatic matching, automatic acceptance or implied availability.
- Private data is minimized, encrypted where sensitive, object-authorized and excluded from public DTOs, logs and notifications.

## Workstreams
1. 6.0 Domain and state machine: define status vocabulary, role-specific transitions, preconditions and terminal states.
2. 6.1 Private enquiry intake: client-owned draft and submission, idempotency, validation and anti-enumeration.
3. 6.2 Concierge triage: private queue, clarification requests, policy screening, decline reasons and assignment.
4. 6.3 Offers and companion response: private offer creation, expiry, companion accept/decline, no auto-confirm.
5. 6.4 Availability and confirmation: timezone-safe availability windows, atomic holds, overlap prevention and final eligibility revalidation.
6. 6.5 Portals and operations: least-privilege client, companion and concierge views; audit timeline and cancellation/dispute workflows.
7. 6.6 Consent and safeguarding: policy-version acknowledgement, separate consent records, withdraw/cancel controls, safeguarding escalation.
8. 6.7 Notifications: transactional outbox, idempotency, minimal notification payloads and no sensitive details in email/SMS.
9. 6.8 Privacy and retention: encrypted private meeting/itinerary details, access logs, retention schedule and Phase 10 erasure integration.

## Proposed state model
DRAFT → SUBMITTED → TRIAGED → NEEDS_INFORMATION → TRIAGED → OFFERED → ACCEPTED → CONFIRMED → COMPLETED

Side/terminal paths: DECLINED, CANCELLED, EXPIRED, DISPUTED. A PAID state is expressly excluded. State transition rules and role authority are specified in PHASE-6-STATE-MACHINE.md.

## Implementation status

The initial 6.0 pure PHP state-machine slice is implemented on the branch. Nine TDD cases cover role authority, participant acceptance, confirmation gates, completion review, cancellation, expiry, invalid/payment states and the non-equivalence of booking confirmation and activity-specific consent. The latest PHP 8.5/8.6 and security workflows passed. Persistence, routes and portals have not yet been implemented.

## Initial implementation slice
Start with a pure PHP state machine and exhaustive unit tests before adding database persistence. Then define a transactional booking service and migrations. Do not expose an HTTP route until authorization, concurrency, eligibility and privacy tests pass.

## Release gates
Booking APIs and portals remain disabled by default. No public booking route, rates, deposits, payment instructions, checkout, wallet/card capture or payment-provider integration. Legal/jurisdiction review, safeguarding policy, privacy impact assessment, retention and actual cPanel deployment remain external approval gates.
