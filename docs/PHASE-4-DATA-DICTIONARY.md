# Phase 4 — Profile Data Dictionary and Authorization Matrix

This document describes the implemented schema in `database/migrations/20261210130000_create_companion_profile_domain.php`. The migration is the executable source of truth; this dictionary records field classification, invariants and authorization expectations.

## Data classification

| Field group | Classification | Publicly serializable |
|---|---|---|
| Public display name, approved biography, broad city/region, approved categories | Public after publication | Yes, allow-listed |
| Internal profile owner ID, draft/revision data, moderation state, reviewer notes | Confidential | No |
| Identity/age provider references, assurance timestamps, case IDs | Restricted | No |
| Raw identity evidence, biometrics, DOB, private contact information | Prohibited from profile domain | No |
| Media originals, EXIF, upload metadata, rights evidence | Restricted | No |
| Approved public media renditions and alt text | Public after publication and rights check | Yes |
| Exact home/work location, private phone/email, personal documents | Prohibited from public projection | No |

## Proposed tables and invariants

### companion_profiles
- UUID primary key; owner_user_id references users.id; one canonical profile owner.
- Unique normalized slug; immutable after publication except controlled redirect workflow.
- Explicit lifecycle state.
- Public-safe fields: display_name, headline, biography, region_label, country_code, published_at.
- Operational timestamps: created_at, updated_at, submitted_at, suspended_at, archived_at.
- Never store DOB, raw identity data, personal email/phone, exact address, rates or payment details.

### companion_profile_revisions
- Unique (profile_id, revision_number).
- Immutable submitted snapshot with submitted_by, submitted_at, moderation status and content hash.
- Draft edits create a new revision or draft snapshot; prior submitted revisions are not overwritten.
- Reviewer decisions bind to exact revision hash to prevent approve-one/release-another races.

### companion_agency_affiliations
- Explicit agency/user/profile association, status, scope and validity interval.
- Agency role never changes canonical profile ownership.
- Every agency access decision verifies active affiliation at request time.

### companion_categories / companion_profile_categories
- Controlled taxonomy with active state and jurisdiction scope.
- Category assignment requires companion consent and reviewer approval where applicable.
- No category implies sexual activity, consent, availability or legal eligibility.

### media_assets
- Private random storage key; original filename is not a storage path.
- Content SHA-256, detected MIME, byte size, dimensions, uploader, scan status, moderation status and retention status.
- Originals remain outside public document root.
- Quarantine is the only initial state; public delivery requires a generated rendition and all gates passing.

### media_rights_grants / media_rights_events
- Asset-specific subject permission, purpose, channels, scope, grant actor/source and timestamp.
- Revocation timestamp and reason are durable.
- `media_rights_events` is append-only and records grant/revoke actor, channel snapshot, reason and time.
- Rights withdrawal blocks delivery immediately; no reliance on cache expiry alone.
- Evidence reference is private and points to controlled evidence storage, not a public URL.

### companion_profile_media
- Associates a media asset with a profile revision.
- Captures ordering, approved alt text, cover selection and publication eligibility.
- No cross-profile reuse without a separate, explicit grant.

### profile_moderation_cases / profile_moderation_events
- Case scoped to profile and exact revision.
- Reviewer must have MFA-gated review permission and valid scope.
- Events are append-only and record actor, decision, reason code and time.
- Reviewer notes are private and never returned by public projection.

### profile_badges / companion_profile_badges / profile_badge_events
- Badge catalogue has server-owned eligibility rules and display priority.
- Assignments carry actor, assignment time, optional expiry, revocation time and reason.
- `profile_badge_events` is append-only for assign/replace/revoke operations.
- VERIFIED derives only from a valid current verification record; AVAILABLE is not implemented until a real availability source exists.
- VIP, EXCLUSIVE, PREMIUM and EDITOR'S PICK require explicit business policy and recorded staff authority.
- Client requests and browser form fields cannot assign badges.

### profile_consent_events / profile_compliance_events / companion_profile_publications
- Consent and jurisdiction decisions have append-only actor, version/status, reason and timestamp history.
- Publication/unpublication events bind profile ID, revision ID/hash, actor and time.
- Public read model includes only the active approved revision and active approved renditions.
- Unpublish/suspension and rights revocation invalidate the public read model synchronously.

## Authorization matrix

| Actor | Own profile | Other profile | Private media | Moderation |
|---|---|---|---|---|
| Companion | Read/edit/submit own | Deny | Own assets only | No |
| Agency manager | Explicit active agency scope only | Deny outside scope | Explicit agency scope only | No by default |
| Content editor | Approved content fields within assigned scope | Assigned scope | No original/evidence access | Limited content review |
| Verification reviewer | No profile editing | Assigned verification case only | No media-rights evidence by default | Verification only |
| Profile moderator | Read review snapshot | Assigned moderation case only | Approved review rendition only | Approve/reject/request changes |
| Super admin | Break-glass only for justified operational need | Controlled | No routine raw evidence access | MFA + audit + dual control for sensitive action |

## Public projection contract
The public projection is an explicit DTO with only slug, display name, headline, approved biography, broad region/country, approved categories, approved public rendition URLs and alt text, approved currently eligible badges, and publication timestamp.

It must never include internal IDs, owner IDs, emails, phone numbers, DOB, verification provider names/references, reviewer notes, case IDs, private storage keys, original filenames, raw upload metadata, or unpublished revisions.

## Migration and retention policy
- The profile schema is implemented by the Phase 4 migration. Changes must be additive migrations; do not rewrite an applied migration checksum.
- All new tables use InnoDB, utf8mb4 and explicit foreign keys/indexes.
- Migration rollback must follow dependency order; integration tests preserve the shared migration ledger.
- Retention and erasure must be compatible with legal holds and the later privacy/erasure workflow.