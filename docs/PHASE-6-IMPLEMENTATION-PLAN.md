# Phase 6 — Private Booking Requests and Concierge Operations

## Objective
Implement a private, auditable booking-request workflow and concierge operations layer. Phase 6 consumes the Phase 3 identity controls, Phase 4 profile eligibility and Phase 5 public discovery. It does not expose public booking or payment flows.

## Design principles
- A request is not a booking; an offer is not acceptance; companion acceptance is not confirmation.
- Confirmation requires both sides' acknowledgements, live eligibility, approved jurisdiction, safeguarding clearance, a reserved availability window and a recorded policy acknowledgement.
- A confirmed booking is not consent to intimacy or any other activity. Consent remains specific, ongoing and withdrawable.
- No automatic matching, automatic acceptance or implied availability.
- Private data is minimized, encrypted before persistence, object-authorized and excluded from public DTOs, logs and notifications.

## Workstreams and verified implementation
1. **6.0 Domain/state machine — implemented.** Role-specific transitions, reason codes, confirmation gates, completion review and non-equivalence of booking and activity consent. Dedicated unit coverage is present.
2. **6.1 Private enquiry intake — partial.** BookingRepository::createDraft persists client-owned draft requests, requires an active verified account, validates timezone and core input, stores only caller-encrypted private payloads, and records an idempotency key and initial event. HTTP intake, submission validation, anti-enumeration and retry-safe concurrent idempotency still require implementation and integration tests.
3. **6.2 Concierge triage — not implemented.** No scoped queue, assignment workflow, clarification lifecycle or operator UI.
4. **6.3 Offers/companion response — partial domain rules only.** State transitions and participant authorization foundation exist; offer persistence, expiry processing and companion portal are not implemented.
5. **6.4 Availability/confirmation — partial, with atomic coordinator foundation.** AvailabilityReservationService serializes reservation attempts on the companion profile row and rejects overlapping active holds. BookingConfirmationService now locks the booking and hold in one transaction, revalidates active verified accounts, current age/identity assurance, published profile and publication consent, approved/allow-listed jurisdiction, current media publication rights, companion acceptance, both participant policy acknowledgements and an active safeguarding clearance, then atomically confirms the hold and booking and writes the event/outbox rows. Direct repository confirmation/completion transitions are blocked. The coordinator still needs database-backed end-to-end and concurrency tests, live HTTP/UI workflows, operational jurisdiction configuration, and a full revalidation of every upstream eligibility dependency. A standalone hold-confirm method was removed to prevent non-atomic confirmation.
6. **6.5 Portals/operations — partial API foundation only.** Added private POST endpoints for client draft intake/submission and participant policy acknowledgement, plus concierge safeguarding review and confirmation. They are gated by BOOKING_WORKFLOWS_ENABLED and CONCIERGE_OPERATIONS_ENABLED, both false by default, and require session CSRF plus same-origin Origin validation. No booking list/detail UI, companion response portal, concierge queue or audit timeline view exists yet.
7. **6.6 Consent/safeguarding — partial.** Added participant policy acknowledgement and MFA-gated safeguarding review services, plus activity-specific consent grant/withdrawal persistence. Confirmation now requires both participants' current policy acknowledgement and a current CLEARED review by a safety reviewer. Activity-specific consent is still not exposed through authenticated participant UI/API; escalation and end-to-end tests remain outstanding.
8. **6.7 Notifications — schema foundation only.** Transactional outbox table exists; no dispatcher, retry policy, template allowlist, or delivery tests.
9. **6.8 Privacy/retention — partial.** `PrivatePayloadCipher` implements versioned XChaCha20-Poly1305 authenticated encryption with booking-ID associated data and retained-old-key decryption. The private intake route encrypts allow-listed contact/itinerary JSON before repository persistence. A separate stable fingerprint key preserves idempotency across encryption-key rotations. Keyring and fingerprint key must be supplied by deployment secret management; rotation tooling, sensitive-read access logging, retention worker, erasure integration and privacy review remain outstanding.

## Schema
The canonical versioned migration is database/migrations/20261210160000_create_private_booking_domain.php. It adds booking requests, append-only transition events, idempotency records, availability windows/holds, policy acknowledgements, safeguarding reviews and notification outbox. It uses InnoDB and foreign keys consistent with the existing migration strategy. No parallel database.sql schema is introduced.

MySQL DDL implicitly commits, so this migration correctly declares itself non-transactional. Runtime state changes use PDO transactions and row locking. Availability overlap prevention still requires an atomic reservation service and database-backed concurrency tests.

## Release gates
Booking APIs and portals remain disabled by default. No public booking route, rates, deposits, payment instructions, checkout, wallet/card capture or payment-provider integration. Legal/jurisdiction review, safeguarding policy, privacy impact assessment, retention, encryption-key management, full CI/security verification and actual cPanel deployment remain external or engineering release gates.
