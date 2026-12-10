# Phase 6 — Implementation Log

## Existing 6.0 work
The initial pure PHP booking state machine was implemented and its transition policy covers client, companion, concierge and system roles. The state machine requires reason codes for decline/cancellation/dispute, enforces confirmation gates and completion review, rejects payment states, and explicitly does not imply activity-specific consent.

## Current repository changes
- Added tests/Unit/BookingStateMachineTest.php to cover state vocabulary, client authority, companion response, all confirmation gates, completion review, mandatory reason codes, expiry, invalid transitions and consent separation.
- Added database/migrations/20261210160000_create_private_booking_domain.php with InnoDB tables for private booking requests, transition event ledger, idempotency, availability windows/holds, policy acknowledgements, safeguarding reviews and transactional notification outbox.
- Added app/Booking/BookingRepository.php with transactional draft creation, active/verified client check, caller-encrypted payload storage, idempotency record, initial event, row-locked transitions, role/resource authorization and append-only transition events.
- Added app/Booking/AvailabilityReservationService.php with companion-profile serialization locking, accepted-request/window ownership checks, overlap rejection, expiring holds and concierge-authorized hold confirmation/release.
- Added tests/Integration/BookingSchemaIntegrationTest.php to verify all eight booking tables use InnoDB, private-payload metadata exists and booking event sequence uniqueness is enforced.
- The repository requires concierge permission booking.manage through the existing authorization service. Companion actions are tied to the owner of the selected companion profile.
- Added app/Booking/PrivatePayloadCipher.php: XChaCha20-Poly1305 authenticated encryption, random nonce per payload, booking-ID associated data, explicit key-version metadata and retained-old-key decryption for controlled rotation. Keys are constructor-injected; deployment secret-manager wiring and rotation operations are not implemented.

## Verification
An earlier test run on commit bd1a7d11d48ba07786df355f0f5ae08186306b7e exposed one incorrect test expectation: the companion decline transition correctly requires a reason code. The test was corrected in commit dd71ba8fa97351d09cf8ab67910ca508f0610bff. PHP CI and Security Analysis for the subsequent schema/repository commits must be checked before claiming a pass.

## Remaining work
This is not Phase 6 completion. Offer creation/expiry, secure confirmation-gate derivation, availability locking and overlap prevention, client/companion/concierge HTTP workflows and views, outbox dispatch, consent withdrawal, safeguarding escalation, encryption/key rotation, retention and erasure integration, and end-to-end concurrency/authorization tests remain.

## Follow-up verification — migration teardown regression

The first complete Phase 6 CI run exposed a test-isolation regression introduced by the booking schema: the identity integration test attempted to drop `companion_profiles` while the new booking foreign keys still referenced it. That teardown failure then contaminated the following profile and discovery integration tests.

The identity integration test now reverses migrations in dependency order: verification operations, private booking domain, companion profile domain, then identity schema. It also removes the booking migration ledger entry during cleanup so subsequent integration tests can reapply the canonical migration chain.

Verified on commit `eebd816888043830fb762ae892e02cc7630e6d88`:
- PHP 8.5: 108 passed, 0 failed; lint, preflight, database connectivity and route/asset smoke tests passed.
- PHP 8.6: 108 passed, 0 failed; lint, preflight, database connectivity and route/asset smoke tests passed.
- Semgrep PHP security analysis: passed.
- Full-history Gitleaks scan: passed.

This resolves the CI regression only. It does not complete the outstanding Phase 6 workstreams listed in the implementation plan.


## Authenticated private-payload encryption slice

Added PrivatePayloadCipher and unit tests for authenticated round-trip, tamper detection, cross-booking ciphertext substitution, key-version rotation and malformed keyring rejection. The class deliberately accepts binary keys through dependency injection; no key material is stored in the repository or database. CI for the newest commit is pending and this slice is not considered verified until both PHP runtime lanes and security workflows complete.

The overall Phase 6 status remains partial: there is still no private booking HTTP intake, concierge queue/assignment/offer service, participant booking portal, atomic final confirmation coordinator, separate activity-consent and safeguarding workflow, outbox dispatcher, retention/erasure worker or comprehensive repository/concurrency integration coverage.


## Additional Phase 6 implementation slice — activity-specific consent

Added `BookingActivityConsentPolicy` and `BookingActivityConsentService`. Consent is explicitly separate from booking state: a grant requires a confirmed booking, an identified booking participant, a configured activity code and an explicit policy version. Withdrawal is recorded as a new immutable `WITHDRAWN` event tied to the participant's consent ID; no booking state or generic acknowledgement is treated as activity consent. The service serializes grant/withdraw operations through the booking row and uses an append-only event table.

Added migration `20261210190000_create_booking_activity_consent_events.php`, policy unit tests and schema integration assertions. Consent UI/HTTP endpoints, activity catalog configuration, safeguarding escalation, and end-to-end participant authentication/authorization integration are still required. This is a domain/service foundation, not a production-enabled consent flow.


## Additional Phase 6 implementation slice — notification outbox dispatcher

Added `BookingNotificationTemplateCatalog` with a fixed allow-list of minimal-content messages and `BookingNotificationOutboxDispatcher`. The dispatcher claims bounded batches using InnoDB row locks with `SKIP LOCKED`, leases rows with a random claim token, sends outside the claim transaction, acknowledges only when the lease token still matches, and applies bounded exponential retry before terminal failure. It deliberately does not render `payload_json` into outbound messages. Added migration `20261210200000_add_booking_outbox_claim_leases.php`, template unit tests and schema assertions for lease/retry columns.

Remaining notification release work: provider delivery integration tests, handling/alerting for terminal failures, scheduled worker wiring, transport-level idempotency to mitigate duplicate delivery after an accepted send followed by a database acknowledgement failure, and operational monitoring. The dispatcher is not yet wired into production entrypoints or enabled by default.



## Audit-ledger privilege compatibility correction

The trigger migration was removed after the MySQL 8.4 CI service rejected trigger creation with error 1419 because binary logging is enabled and the migration account lacks `SUPER`. We do not weaken MySQL's binary-logging safety settings or require a server-wide privilege unavailable on shared hosting. Booking and consent event ledgers are append-only through application services (INSERT-only APIs); deployments should additionally provision a restricted runtime DB principal with SELECT/INSERT but no UPDATE/DELETE on these ledgers where table-level grants are available. The application currently shares a configured DB account for runtime and migrations, so that privilege separation remains a deployment hardening item, not a claimed DB-enforced control.


## Confirmation and safeguarding coordinator slice

- Added `BookingConfirmationEligibilityPolicy` with a fail-closed allow-list of ISO alpha-2 jurisdictions, an explicit policy version, distinct participant identities, accepted-request/active-hold checks and required live eligibility facts.
- Added `BookingConfirmationService`. It locks the booking, current profile/revision, participant account and verification rows, policy acknowledgements, safeguarding review and availability hold; revalidates current age/identity assurance, profile publication consent and media rights; and atomically updates the hold and booking, appends the transition event and enqueues minimal notifications.
- Direct `BookingRepository::transition` calls can no longer set CONFIRMED or COMPLETED from caller-provided booleans. The standalone availability-hold confirm method was removed so hold confirmation occurs only inside the booking coordinator.
- Added `BookingPolicyAcknowledgementService` for client/companion acknowledgement of the configured booking policy and `BookingSafeguardingReviewService` for MFA-gated safety-review decisions.
- Added migration `20261210220000_add_booking_manage_permission.php`: the concierge_operator role receives booking.manage with MFA required.
- Added `BookingHttpController` with session-CSRF and same-origin-protected POST endpoints for policy acknowledgement, safeguarding review and booking confirmation. Routes are wired only when both `BOOKING_WORKFLOWS_ENABLED` and `CONCIERGE_OPERATIONS_ENABLED` are true; both remain false in `.env.example`. The controller intentionally returns generic failure codes rather than private booking details.
- Added CI smoke assertions that the booking action routes remain 404 while the feature flags are disabled.

Verification at commit `e77046d6164f4e704867d73eaa8c5ca015f1949d`: PHP 8.5 and 8.6 each passed 125 tests, lint, preflight, database connectivity and route/asset smoke tests; Security Analysis passed. Subsequent confirmation-controller, feature-flag and documentation changes are not included in that verified commit and require a fresh full run.

Remaining gaps are still material: no private intake endpoint, no queue/assignment/clarification UI, no offer persistence or companion acceptance portal, no expiry worker, no client/companion/concierge dashboards or timeline, no scheduled outbox worker, no activity-specific consent UI/API, no retention/erasure worker, no key-management integration and no full confirmation/availability concurrency integration tests.


## Private intake, encryption and idempotency slice

- Added `BookingIntakeService` and private POST routes to create a draft and submit it. The controller requires a live session, session-bound CSRF token and exact same-origin Origin header; booking routes remain disabled unless both existing booking/concierge flags are enabled.
- Private payloads are accepted only as bounded JSON objects with an explicit allow-list of contact and itinerary fields. The intake service canonicalizes the JSON, encrypts it using XChaCha20-Poly1305 with the generated booking ID as associated data, and passes ciphertext/key version only to the repository.
- Added a separate stable HMAC fingerprint key to `PrivatePayloadCipher`. Fingerprints are deterministic across encryption-key rotation; the fingerprint key must remain stable until idempotency records expire.
- `BookingRepository::createDraft` accepts a booking ID and stable payload fingerprint, computes idempotency over canonical request identity rather than randomized ciphertext, and recovers from duplicate-key races by reading the committed idempotency row. Reusing a key with changed request content is rejected.
- The repository serializes per-client draft creation on the user row and enforces a maximum of 10 new private enquiries per hour. Integration coverage verifies the limit, ciphertext-independent retry identity and changed-payload conflict.
- Added a CI smoke test proving intake, submit, policy acknowledgement and concierge confirmation routes return 404 when feature flags are disabled.
- Added configuration placeholders for encryption keyring, active key version, stable fingerprint key, approved jurisdictions and booking policy version. If booking flags are enabled without valid keys or approved jurisdictions, startup fails closed.

The code still does not provide client/companion booking dashboards, concierge queue/assignment, offer persistence and response, expiry worker, scheduled notification worker, activity-specific consent endpoints, retention/erasure, or full concurrent availability/confirmation integration coverage. Phase 6 remains open.


## Additional backend/API completion work — 2026-12-10

### Concierge and offer lifecycle
- Added a bounded, private concierge queue projection; it never selects client IDs or encrypted payload fields.
- Added MFA-gated triage, assignment/reassignment and reason-coded clarification requests.
- Queue visibility and private detail reads are restricted to unassigned or currently assigned work. An unrelated concierge cannot take over an assigned request or read its private detail.
- Added a persisted booking-offer table and service. Offers are created only by the assigned concierge; only the selected active companion account can respond. Companion acceptance and decline are transactional, decline requires a reason code, and the worker expires due offers in bounded locking batches.
- Cancellation closes any outstanding offer. Expiry is idempotent and stale offers are closed rather than left open.
- Triage, offer creation and companion response revalidate the configured jurisdiction and current age/identity assurance for relevant participants. Offer creation also requires a published, consented, jurisdiction-matching companion profile.

### Clarification and participant consent
- Client clarification responses are merged into the existing private payload, re-encrypted using booking-ID associated data and recorded without plaintext in events or notifications.
- Clarification retries are idempotent across JSON key ordering; changed content under the same idempotency key is rejected.
- Added authenticated activity-consent grant and participant-only withdrawal endpoints. The activity-code allow-list is intentionally empty by default.

### Portal read models and privacy audit
- Added client booking list/detail, companion offer list/detail and concierge queue/detail read models and protected GET routes.
- Client and assigned-concierge detail reads decrypt only after object authorization and emit BOOKING_PRIVATE_PAYLOAD_READ security events. Companion projections deliberately exclude client identifiers and private contact/itinerary details.
- Added disabled-by-default CI smoke checks for all new read/write routes.

### Notification operations
- Added CLI commands booking:offers:expire and booking:notifications:dispatch. They require both booking feature flags.
- Outbox tests cover successful delivery, repeat dispatch, retry backoff and terminal failure state. Provider-level idempotency is not implemented; delivery remains at-least-once around the transport/acknowledgement boundary.

### Verification snapshot
- Code tree at commit 96cd0d6b973a411d0ec663b3f3a131c71fa0884c passed PHP CI on PHP 8.5 and 8.6: 130 tests passed, 0 failed on each lane; preflight, database connectivity and disabled-route smoke checks passed.
- Security Analysis passed on the same tree (Semgrep PHP analysis and full-history Gitleaks).
- The Phase 6 branch was fast-forwarded to that verified tree. The subsequent documentation-only plan reconciliation does not alter application code and will trigger its own CI run.

### Remaining blockers — Phase 6 is not closed
- No rendered client, companion or concierge portal UI; only protected JSON APIs/read models exist.
- Availability-window management workflow and database-backed concurrent reservation/confirmation tests remain outstanding.
- No client-facing cancellation/dispute/completion workflow UI or end-to-end confirmation/availability orchestration coverage.
- No cPanel cron installation, delivery alerting, or provider-level notification idempotency.
- No key-rotation worker/runbook, retention/erasure worker, legal-hold workflow or approved retention schedule.
- Safeguarding escalation operations and operational reviewer training remain outstanding.
- Database-level audit immutability/privilege separation remains a deployment hardening item; the MySQL trigger approach was removed after reproducing error 1419 under shared-host privileges.
- Full Phase 0–5 code acceptance audit and all external launch gates must be closed before Phase 7.
