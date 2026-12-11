# Phase 6 — Private Booking and Concierge Operations

## Objective

Deliver a private, auditable booking-request and concierge workflow on the cPanel-first PHP/MySQL modular monolith. Phase 6 consumes identity controls from Phase 3, profile/media eligibility from Phase 4 and public discovery from Phase 5. It introduces no public booking checkout or payment processing.

## Non-negotiable invariants

- A private enquiry is not a booking. An offer is not acceptance. Companion acceptance is not confirmation.
- Confirmation requires current participant eligibility, approved jurisdiction, policy acknowledgements from both participants, current safeguarding clearance and an atomically reserved availability window.
- Booking confirmation never implies consent to intimacy or any other activity. Activity consent is separate, activity-specific, ongoing and withdrawable.
- No automatic matching, acceptance or implied availability.
- Exact contact and itinerary data are minimized, encrypted before persistence, decrypted only after object authorization and never included in public projections, logs or outbound notifications.
- Booking routes remain disabled unless both booking feature flags are explicitly enabled. Jurisdiction and activity-code allow-lists fail closed when empty.

## Implementation status

| Workstream | Code status | Evidence |
|---|---|---|
| 6.0 Domain and state machine | Implemented | Role-specific transitions, reason codes, no payment states, dedicated confirmation/completion coordinators and unit coverage |
| 6.1 Private intake | Implemented | Authenticated client draft, submit, encrypted clarification, stable HMAC idempotency, duplicate-race recovery and per-client rate limit |
| 6.2 Concierge operations | Implemented | MFA-gated queue, triage, assignment/reassignment, clarification, scoped private detail and state-valid actions |
| 6.3 Offer lifecycle | Implemented | Persisted offers, companion-only accept/decline, expiry worker and cancellation handling |
| 6.4 Availability and confirmation | Implemented | Companion-profile serialization, overlap rejection, availability-window lifecycle, temporary holds, atomic confirmation and database-backed concurrency test |
| 6.5 Portals | Implemented | Client, companion, concierge and restricted safeguarding interfaces with accessible forms, status and audit timelines |
| 6.6 Consent and safeguarding | Implemented | Separate participant activity consent, participant-only withdrawal, MFA-gated review, independent reviewer handoff, generic escalation notifications and confirmed-booking freeze |
| 6.7 Notifications | Implemented | Transactional outbox, allow-listed templates, leased bounded dispatch, retry/dead-letter state, CLI worker and operational runbook |
| 6.8 Privacy and retention | Implemented | Versioned payload encryption, independent stable fingerprint key, audited private reads, retention worker, key rotation worker and MFA-gated legal holds |

## Security and lifecycle controls

- Session rotation preserves MFA assurance and the original absolute session expiry.
- Private POST routes require a live session, session-bound CSRF and same-origin Origin validation.
- Concierge and safeguarding actions require the appropriate MFA-gated permission and booking-scoped authorization.
- Confirmation and completion cannot be invoked through direct repository transitions.
- BLOCKED/ESCALATE safeguarding decisions on a confirmed booking move it to DISPUTED. The reviewer who made the blocking/escalating decision cannot clear it. A second authorized reviewer is required.
- A disputed booking can be completed only by its assigned concierge, after current independent safeguarding clearance and an explicit DISPUTE_RESOLVED decision. A dispute raised after completion cannot create a second completion.
- Privacy holds have a per-booking ordered audit sequence and prevent private-payload erasure.
- Maintenance batches use InnoDB row locking and SKIP LOCKED where concurrent workers may overlap.

## Verification baseline

Merged main code tree 37decaf4de13db72cee5317203092c04f408031f (PR #12 plus forensic corrections in PR #13):
- PHP 8.5: 133 passed, 0 failed.
- PHP 8.6: 133 passed, 0 failed.
- PHP lint and browser JavaScript syntax checks passed.
- Application preflight, database connectivity and disabled-by-default route/asset smoke tests passed.
- Security Analysis passed, including Semgrep PHP analysis and full-history secret scanning.

This is an automated code verification snapshot, not proof of a live cPanel deployment or legal approval. Documentation closeout changes are being committed separately and will receive a fresh verification run.

## Known residual constraints and release gates

1. Booking feature flags remain false by default. The jurisdiction allow-list must be approved and configured before activation.
2. Activity-specific consent codes remain empty until the exact activities and policy version are approved.
3. The retention period must be set from an approved schedule; the worker fails closed if it is unset. The erasure hook purges eligible private booking payloads, not entire user accounts or every identity/safeguarding record.
4. The cPanel cron entries in CPANEL-BOOKING-OPERATIONS.md are templates; they have not been installed on a live host.
5. Native PHP mail delivery is at-least-once. A transport acceptance followed by a failed database acknowledgement can produce a duplicate. Provider-level idempotency is not available in the current mail adapter.
6. Event ledgers are append-only through application services. Database-level UPDATE/DELETE privilege separation is still a deployment hardening task; MySQL trigger enforcement was removed after reproducing error 1419 under the shared-host privilege model.
7. The repository currently uses the configured DB account for runtime and CLI migration work. Separate runtime/migration DB credentials remain a deployment hardening item.
8. Full account erasure, comprehensive privacy-rights request orchestration, provider mail authentication, live backup/restore, production monitoring and cPanel deployment certification remain external or later-phase work.
9. Legal classification, approved jurisdictions, DPIA/privacy review, retention/legal-hold policy, safeguarding training and IP provenance/assignment evidence require human sign-off.

## Prior-phase baseline

Phase 0 is a discovery/specification phase, not an application-code phase. Phase 1, Phase 2, Phase 3, Phase 4 and Phase 5 implementation PRs are merged to main. Main commit 8a39909403b67b9c90321c8ed20ccdfa81238a9f passed PHP CI and Security Analysis. Phase 3 WebAuthn/passkeys are explicitly documented as deferred; manual accessibility, IP/legal, media and live deployment gates remain distinct from code completion.

## Phase transition

Phase 6 implementation and all six post-merge forensic corrections are merged to main (PR #12 and PR #13). Exact PR #13 head 1c333840d0babdcbae31bba485ca3f6fe912334e passed PHP 8.5 and 8.6 (133 tests each, zero failures), PHP lint, JavaScript syntax, preflight, database connectivity, route/asset smoke tests and Security Analysis. Post-merge main commit 37decaf4de13db72cee5317203092c04f408031f passed the same PHP 8.5/8.6 and Security Analysis workflows. Phase 6 code implementation is closed. Production activation remains blocked on the human/operational gates listed above. Phase 7 may begin with a charter based on the founder's previously supplied manual payment-coordination requirements; no processor integration, checkout, payment capture or provider logo may be enabled without the specific written legal/provider approvals.
