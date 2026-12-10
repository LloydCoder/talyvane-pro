# Phase 6 — Proposed Data Model

The final schema is not frozen until migrations and service invariants are reviewed. All records use opaque UUIDs, UTC timestamps, foreign keys and append-only event history where appropriate.

## Core tables
- booking_requests: owner client, companion profile, state, category, broad area, requested time window/timezone, client acknowledgement version, created/updated timestamps and optimistic version.
- booking_participants: booking, user, role, participation status; unique per booking/user/role.
- booking_offers: booking, companion, offer expiry, private non-payment terms, response status, accepted/declined timestamps.
- availability_windows: companion, start/end UTC, timezone, status, source and revision.
- availability_holds: booking, companion, start/end UTC, hold expiry, status; transactionally protected against overlapping confirmed/held windows.
- booking_events: append-only from/to state, actor, role, reason code, request idempotency key, timestamp and safe metadata.
- booking_consents: participant, consent/policy type, policy version, acknowledged/revoked timestamps, evidence hash and provenance. Not a substitute for ongoing activity-specific consent.
- booking_private_details: booking, encrypted meeting/contact/itinerary fields, encryption key version, access policy and retention timestamp. Never projected publicly.
- concierge_assignments: booking, concierge user, scope, assignment lifecycle and reason.
- concierge_private_notes: encrypted, separately permissioned, reason-coded notes.
- booking_notification_outbox: event id, recipient, template key, minimal payload, idempotency key, delivery status and retry schedule.

## Data boundaries
- Public profile/search/sitemap DTOs must not join or serialize any booking table.
- Notification payloads contain only a generic update and authenticated deep link; never addresses, exact times, identity status or private notes.
- No payment, card, bank, crypto, deposit, price or settlement table is introduced in Phase 6.
- Exact meeting details are encrypted and only revealed to authorized participants at the policy-approved point.
- Define retention, legal-hold and erasure behavior before production migration.
