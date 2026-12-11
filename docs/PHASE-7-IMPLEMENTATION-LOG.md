# Phase 7 — Implementation Log

**Status:** In progress. This document records code implementation separately from legal, provider and production release approval.

## Merged

- PR #16: Phase 7 charter, merged as `a90e33362e28cc64b793222448610e31dc9c311d`.
- PR #17: shared public Payment Methods & Policy footer, merged as `b4d8ad93f7a150a23734c3b1c15d22ea19179f06`.
  - Public pages explain that payment arrangements and instructions are issued privately.
  - Public copy asks clients to confirm the method before paying, retain receipts and verify details through official channels.
  - No public provider names, account details, wallet addresses, QR codes or payment links.

## Implemented on the Phase 7 branch

PR #18: https://github.com/LloydCoder/talyvane-pro/pull/18

- Approval registry is scoped to method, provider, legal entity, jurisdiction, exact service/activity, evidence reference, policy version and effective/expiry dates.
- Provider approval submission is pending by default. A second, distinct, MFA-authenticated super administrator with the separate review permission must approve it. The submitter cannot approve their own record.
- Suspending an approval revokes every active instruction issued under that approval. Client list, detail and receipt-submission paths recheck current approval state and expiry.
- Public method discovery fails closed for missing, mismatched, pending, suspended or expired approvals.
- Private booking terms use integer minor-unit amounts, enforce a 50% minimum deposit and require the remaining balance only after the scheduled appointment and completion of the agreed service.
- Client terms acknowledgement is recipient-bound and required before instructions can be issued.
- Private instructions and receipt references use XChaCha20-Poly1305 authenticated encryption with booking, record and purpose binding; a controlled key-rotation command is included.
- Administrator mutations and manual receipt review require a recent MFA session and explicit permission. Approval review is separate from approval submission.
- Client retrieval is authenticated, recipient-bound, expiring and revocable. Receipt submission is cumulative-capped at the agreed deposit; receipt status becomes VERIFIED only after manual administrator review.
- Adds retryable generic notification outbox and cPanel CLI dispatch. Notifications contain no payment instructions or secrets.
- Adds the administrator workspace for provider approval submission/review, booking terms, instruction issuance and manual receipt review.
- Adds the client workspace for viewing/acknowledging terms, viewing private instructions and submitting receipts.
- Forms use same-origin CSRF tokens; private workspaces are no-store and noindex. Feature flag `PAYMENT_COORDINATION_ENABLED` defaults to false.
- Regression coverage includes migration/schema constraints, dual-control approval, exact scope publication, client recipient isolation, instruction revocation, deposit caps, receipt verification and workspace output safety.
- Corrects the prior media-rights time-boundary regression in discovery, public profile and media delivery queries so future-dated revocation timestamps are evaluated against the requested time.

## Verification boundary

PR #18 must pass PHP 8.5 and PHP 8.6 CI, secret scanning and Semgrep on its final head before merge. The code does not enable payment methods or provider logos without written approval evidence for the exact legal entity, activity and jurisdiction. Provider marks are intentionally absent unless licensed assets and that approval evidence are available.

## Explicit non-goals

- No checkout, processor API, payment capture, card storage, wallet custody/signing, automated transfer or automated refund.
- No public prices, account numbers, wallet addresses, QR codes, payment links or payment instructions.
- No provider logo is enabled by code alone. Written approval for the exact entity, activity and jurisdiction remains required.

## Remaining implementation/release gates

- PR #18 review and CI must pass before merge.
- Final PR review and full CI verification remain required before merge.
- Public logo presentation remains conditional on actual written provider approvals and must not be enabled in their absence.
- Add end-to-end integration coverage for approval → terms → acknowledgement → instruction issuance → client retrieval → receipt submission → manual verification, including cross-client denial, expiry, revocation, concurrency and audit-failure behavior.
- Confirm the notification worker and migration against the target shared-host MySQL version; configure cron only after all release gates are signed off.
- Review database privileges so audit ledgers are append-only to application roles; validate encryption key provisioning, backup and rotation.
- Legal classification, provider approval, privacy/DPIA and retention sign-off, safeguarding sign-off, and live cPanel deployment/restore verification remain external gates.

## Phase 6 and earlier phase boundary

Phase 6 implementation is merged and documented as complete, but production activation remains gated. Phase 3 WebAuthn/passkey authentication was deferred, and Phase 0 foundation-template/IP provenance was not conclusively established by a full source and chain-of-title audit. These are not silently reclassified as complete by Phase 7.
