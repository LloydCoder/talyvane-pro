# Phase 4 — Companion Profiles, Media Rights and Moderation

## Objective
Deliver a secure, consent-governed companion profile domain and staff moderation workflow. This phase builds on Phase 3 identity/access; it does not activate public identity endpoints or create booking, payment, or adult-service transaction functionality.

## Scope boundaries
- Companion-owned profile creation, editing, draft saving, submission and withdrawal.
- Server-side ownership and scoped authorization for every profile and media object.
- Reviewable profile revisions with immutable moderation history.
- Separate companion account, profile ownership, age-assurance result, identity proofing, and media-publication permission.
- Private media asset intake, validation, quarantine, rights/consent records, approved renditions and publication eligibility.
- Profile categories and editorial badges with server-enforced eligibility.
- Moderation queue, approve/reject/request-changes/suspend/archive actions and reason codes.
- Public profile projection only for approved, published, currently eligible records.
- Audit events for access, edits, rights changes, moderation, and publication.

## Explicit exclusions
- No public booking, payment, checkout, rates, deposits or payment instructions.
- No raw identity documents, biometric templates, date of birth, private contact details, precise residential location or provider payloads in public records.
- No public profile publication before applicable age/identity checks, media rights, consent, legal eligibility and moderation approvals.
- No automated inference of availability, verification, exclusivity or premium status.
- No profile publication by staff without recorded authority and a valid moderation decision.
- No import of legacy V-Prive source, profiles, images or database data without documented rights and provenance.

## Domain model (initial proposal; validate before migration)
- companion_profiles: canonical owner, stable public slug, lifecycle state, public-safe profile fields, timestamps.
- companion_profile_revisions: immutable submitted snapshots, revision number, submitter and review state.
- companion_categories and companion_profile_categories: controlled taxonomy and scoped associations.
- media_assets: private original storage metadata, checksum, MIME/size/dimensions, scan state, uploader and retention state.
- media_rights_grants: asset-specific subject permission, permitted purposes/channels, grant/withdrawal timestamps and private evidence reference.
- companion_profile_media: profile/revision/asset association, ordering, alt text and publication status.
- profile_moderation_cases and profile_moderation_events: reviewer, scope, decision, reason code, timestamps and append-only event history.
- profile_badges: controlled badge catalogue and eligibility rules; assignment records must reference verified server-side conditions.
- companion_profile_publications: explicit publication/unpublication history and actor.

## Lifecycle
DRAFT -> SUBMITTED -> IN_REVIEW -> CHANGES_REQUESTED -> SUBMITTED -> APPROVED -> PUBLISHED
Additional exception states: REJECTED, SUSPENDED, WITHDRAWN, ARCHIVED.
Transitions are explicit and actor-authorized. A published profile becomes non-public immediately if required age assurance expires/revokes, media permission is withdrawn, the account is suspended, or moderation suspends publication.

## Security and privacy requirements
- Deny by default; every profile, revision, media asset, rights grant and moderation case uses object-level authorization.
- Companion can manage only their own profile and permitted assets; agency scope is explicit and cannot imply ownership.
- Reviewers require Phase 3 MFA-gated moderation permission and assigned case scope.
- Separate public projection queries from private operational tables; do not serialize database rows directly.
- Media originals stay outside the web root. Validate file signatures, MIME, dimensions and size; randomize storage names; reject SVG/HTML and executable formats; quarantine until malware scanning and moderation pass.
- Generate metadata-stripped renditions; remove EXIF/GPS; serve via controlled public rendition handler only after publication.
- Rights withdrawal must immediately block public delivery and queue derivative deletion/revocation.
- CSRF, CSP, upload rate limits, path traversal protections, content-disposition and cache controls are mandatory.
- No external image or verification provider is selected in this phase.
- Retention/deletion rules must align with Phase 0 privacy decisions and future Phase 10 workflows.

## Acceptance criteria
1. Companion A cannot read, edit, submit, publish, or download Companion B's private profile/revisions/media.
2. Agency staff cannot access a profile without an active, explicit agency affiliation and scoped permission.
3. A profile cannot be published without all required checks passing.
4. A withdrawn media grant blocks the asset and all public renditions immediately.
5. Public profile responses contain only explicitly allow-listed fields.
6. Profile revision history and moderation decisions are append-only and attributable.
7. Badge eligibility is evaluated server-side; UI input cannot self-assign VERIFIED/AVAILABLE/VIP.
8. All lifecycle transitions and failure paths have integration tests against MySQL.
9. Upload security tests cover polyglots, MIME spoofing, oversized files, traversal, SVG/script payloads and metadata stripping.
10. CI, Semgrep, Gitleaks, migration rollback/reapply and route smoke tests pass.

## Delivery sequence
- 4.0 Threat model, state machine, field classification, authorization matrix and data dictionary.
- 4.1 Migrations and domain services with TDD.
- 4.2 Profile ownership, revisioning and lifecycle.
- 4.3 Media intake, quarantine, rights grants and safe renditions.
- 4.4 Moderation queues, decisions and audit history.
- 4.5 Categories, badges and public-safe projection.
- 4.6 Companion portal screens and operational integration.
- 4.7 MySQL integration, security tests, accessibility, docs and deployment verification.

## Release gates
Phase 4 engineering completion is separate from production launch. Legal/jurisdiction approval, provider/host validation, real identity verification, safeguarding review, media-rights proof, DPIA and cPanel deployment remain independent gates.