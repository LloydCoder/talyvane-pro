# Phase 6 — Threat Model and Residual Risk

## Assets

Private enquiries; client and companion account identifiers; encrypted contact/itinerary payloads; companion availability; offer and booking status; policy acknowledgements; activity-consent history; safeguarding decisions; legal holds; notification destinations; audit history.

## Trust boundaries

Client browser, companion portal, concierge workspace, restricted safeguarding interface, PHP application, MySQL/InnoDB, private storage, notification outbox/provider and cPanel deployment host.

## Threats and controls

| Threat | Control |
|---|---|
| IDOR across bookings, profiles or offers | Object-level ownership checks on every read/write; assigned-concierge scope; companion ownership; generic not-found responses |
| CSRF and cross-origin writes | Session-bound CSRF tokens and exact same-origin Origin checks on private POST actions |
| Session fixation or assurance downgrade | Session rotation revokes the old bearer token, preserves MFA assurance and does not extend original absolute expiry |
| Unauthorized state changes | Central state machine, dedicated confirmation/completion coordinators and reason-coded transitions |
| Double booking / concurrent workers | Companion-profile serialization, transactional holds, overlap checks, row locks and SKIP LOCKED maintenance batches |
| Request replay or duplicate drafts | Stable keyed HMAC fingerprint, per-client idempotency, duplicate-key race recovery and changed-payload conflict detection |
| Sensitive data leakage | Allow-listed payload fields, XChaCha20-Poly1305 encryption with booking-ID associated data, authorized decryption and access audit |
| Notification disclosure | Fixed allow-listed generic templates; payload_json is not rendered; no addresses, identity evidence or case details in messages |
| Consent conflation | Booking acceptance, policy acknowledgement and activity-specific consent are distinct; participant-only withdrawal events |
| Safeguarding reviewer conflict | MFA-gated scoped permissions, participant/concierge independence checks, two-person follow-up after BLOCKED/ESCALATE and generic reviewer notices |
| Legal hold bypass | MFA-gated booking.privacy.manage permission, locked booking update, ordered hold events and retention exclusion |
| Retention race | Bounded locked purge batches, SKIP LOCKED and recheck of terminal state/hold before deleting encrypted payload |
| Public exposure | Feature flags disabled by default; no public booking routes or booking fields in discovery/search/sitemap projections |
| Audit tampering | Application services append events and never update/delete event rows; database-level privilege separation remains a deployment requirement |

## Residual risks and explicit limitations

- Email delivery is at-least-once. A successful transport send followed by a failed database acknowledgement may produce a duplicate; the native PHP mail adapter has no provider idempotency key.
- Runtime and migration database credentials are not yet separated in application configuration. Production should use least-privilege table grants.
- Database triggers for immutable ledgers were removed after MySQL 8.4 error 1419 under the shared-host privilege model. Application append-only behavior is not a substitute for database privilege separation.
- Retention purges eligible encrypted booking payloads, not entire accounts, identity evidence or every personal-data category.
- cPanel cron templates are documented but not installed or verified on a live host.
- Legal classification, jurisdiction approvals, DPIA, retention schedule, processor contracts, safeguarding training, provider mail authentication, IP provenance and contributor assignment require human evidence and sign-off.
- The booking and consent allow-lists remain fail-closed until approved configuration is supplied.
