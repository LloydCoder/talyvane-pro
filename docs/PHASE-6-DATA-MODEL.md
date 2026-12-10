# Phase 6 — Implemented Data Model

This document describes the schema actually delivered by the Phase 6 migrations. All transactional domain tables use InnoDB, UUID identifiers and UTC timestamps.

## Booking domain

- booking_requests — client owner, selected companion profile, service/jurisdiction, lifecycle status, assignment, requested window/timezone, encrypted private payload ciphertext/key version, retention purge timestamp and current privacy-hold timestamp.
- booking_events — ordered transition/review event ledger with per-booking sequence number, from/to state, actor, actor role, reason code, safe context and occurrence time.
- booking_idempotency — client request key and stable keyed payload fingerprint; prevents duplicate draft/clarification requests and rejects changed payload under a reused key.
- booking_offers — persisted private offer history, selected companion profile, offer expiry, response state, reason code and response timestamps.
- booking_availability_windows — companion-owned availability windows with UTC start/end and lifecycle state.
- booking_availability_holds — temporary/confirmed reservations linked to a booking and availability window; locking and overlap checks prevent double reservation.
- booking_policy_acknowledgements — participant, booking, policy version and acknowledgement provenance.
- booking_safeguarding_reviews — reviewer, outcome, reason code, reviewed time and supersession marker.
- booking_completion_reviews — assigned concierge completion decision and reason code.
- booking_activity_consent_events — participant-specific activity consent grant/withdrawal events, activity code and policy version.
- booking_privacy_hold_events — ordered per-booking legal-hold placement/release events, actor and reason code.
- booking_notification_outbox — recipient, allow-listed template key, minimal payload, lease/claim token, retry state and terminal failure metadata.

## Identity and authorization dependencies

Phase 6 reuses users, roles, user_roles, permissions, role_permissions, auth_sessions, auth_session_csrf_tokens and security_events. New MFA-gated permissions include booking.manage for concierge operators and booking.privacy.manage for security administrators/super administrators. Safeguarding uses the existing safety.case.read and safety.case.manage permissions.

## Deliberate data boundaries

- There is no separate booking_participants table; client_user_id and companion_profile_id on booking_requests identify the two parties.
- There is no plaintext booking_private_details table. Private contact/itinerary JSON is encrypted in booking_requests before persistence.
- Concierge assignment is represented on booking_requests; private concierge notes are not part of Phase 6.
- Public discovery/search/sitemap projections do not join booking tables.
- Companion projections omit client identifiers and private contact/itinerary fields.
- Outbound notification templates do not render payload_json and do not include addresses, identity evidence or safeguarding case detail.
- No payment, pricing, card, bank, crypto, deposit, checkout or settlement table exists in Phase 6.

## Retention and audit

The retention worker clears encrypted private payload ciphertext and key-version metadata only for eligible terminal bookings after the configured retention period. A privacy hold prevents purge. The legal-hold service requires an active MFA-authenticated user with booking.privacy.manage and appends ordered placement/release events plus security events. This does not constitute full account erasure.

Booking and consent audit ledgers are append-only through application services. Database-level UPDATE/DELETE privilege separation is still required as a deployment hardening control; trigger enforcement was removed after MySQL 8.4 error 1419 under the shared-host privilege model.
