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
5. **6.4 Availability/confirmation — partial.** Availability windows and holds are represented in the schema. AvailabilityReservationService serializes reservation attempts on the companion profile row, verifies accepted request/profile/window alignment, rejects overlapping active holds, and supports concierge hold confirmation/release. It still needs expiry processing, end-to-end integration tests, and atomic coupling between a confirmed hold and the booking's final eligibility/state transition. The service does not independently prove age, identity, jurisdiction, policy or safeguarding gates. Do not treat caller-provided booleans as proof of eligibility.
6. **6.5 Portals/operations — not implemented.** No client, companion or concierge booking portal or audit timeline UI.
7. **6.6 Consent/safeguarding — schema foundation only.** Policy acknowledgement and safeguarding review tables exist. Separate activity-specific consent, withdrawal, escalation policy and verified gate service remain outstanding.
8. **6.7 Notifications — schema foundation only.** Transactional outbox table exists; no dispatcher, retry policy, template allowlist, or delivery tests.
9. **6.8 Privacy/retention — partial.** `PrivatePayloadCipher` implements versioned XChaCha20-Poly1305 authenticated encryption with booking-ID associated data and retained-old-key decryption. Deployment key management/wiring, sensitive-read access logging, retention worker, erasure integration and privacy review remain outstanding.

## Schema
The canonical versioned migration is database/migrations/20261210160000_create_private_booking_domain.php. It adds booking requests, append-only transition events, idempotency records, availability windows/holds, policy acknowledgements, safeguarding reviews and notification outbox. It uses InnoDB and foreign keys consistent with the existing migration strategy. No parallel database.sql schema is introduced.

MySQL DDL implicitly commits, so this migration correctly declares itself non-transactional. Runtime state changes use PDO transactions and row locking. Availability overlap prevention still requires an atomic reservation service and database-backed concurrency tests.

## Release gates
Booking APIs and portals remain disabled by default. No public booking route, rates, deposits, payment instructions, checkout, wallet/card capture or payment-provider integration. Legal/jurisdiction review, safeguarding policy, privacy impact assessment, retention, encryption-key management, full CI/security verification and actual cPanel deployment remain external or engineering release gates.
