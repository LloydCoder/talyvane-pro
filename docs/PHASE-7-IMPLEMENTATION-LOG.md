# Phase 7 — Implementation Log

**Status:** In progress. This document records code implementation separately from legal, provider and production release approval.

## Merged

- PR #16: Phase 7 charter, merged as `a90e33362e28cc64b793222448610e31dc9c311d`.
- PR #17: shared public Payment Methods & Policy footer, merged as `b4d8ad93f7a150a23734c3b1c15d22ea19179f06`.
  - Public pages explain that payment arrangements and instructions are issued privately.
  - Public copy asks clients to confirm the method before paying, retain receipts and verify details through official channels.
  - No public provider names, account details, wallet addresses, QR codes or payment links.

## Backend implementation under review

PR #18: https://github.com/LloydCoder/talyvane-pro/pull/18

- Adds approval records scoped to method, provider, legal entity, jurisdiction, exact activity/service code, evidence reference, policy version and effective/expiry dates.
- Public method lookup is scoped to the exact jurisdiction, legal entity and activity. Missing, mismatched, suspended or expired approvals return no method.
- Adds private booking terms and integer minor-unit deposit validation (minimum 50%).
- Requires client acknowledgement before issuing instructions.
- Encrypts instruction text and receipt references with the existing versioned authenticated booking-payload cipher.
- Admin mutations and manual receipt review require an explicit permission, MFA-authenticated session and recent authentication.
- Client retrieval is recipient-bound and expires; administrators can revoke instructions.
- Receipt submissions are not considered paid until a privileged reviewer records a manual verification decision.
- Adds generic email outbox records, leased/retryable dispatch and a CLI command. Notification content never contains payment details.
- Adds integration schema checks and policy unit tests.
- The feature flag `PAYMENT_COORDINATION_ENABLED` defaults to false.

## Explicit non-goals

- No checkout, processor API, payment capture, card storage, wallet custody/signing, automated transfer or automated refund.
- No public prices, account numbers, wallet addresses, QR codes, payment links or payment instructions.
- No provider logo is enabled by code alone. Written approval for the exact entity, activity and jurisdiction remains required.

## Remaining implementation/release gates

- PR #18 review and CI must pass before merge.
- Build and verify the administrator-facing workflow UI and the client terms/receipt presentation; the current controller exposes authenticated endpoints, not a complete operational UI.
- Public logo presentation remains conditional on actual written provider approvals and must not be enabled in their absence.
- Add end-to-end integration coverage for approval → terms → acknowledgement → instruction issuance → client retrieval → receipt submission → manual verification, including cross-client denial, expiry, revocation, concurrency and audit-failure behavior.
- Confirm the notification worker and migration against the target shared-host MySQL version; configure cron only after all release gates are signed off.
- Review database privileges so audit ledgers are append-only to application roles; validate encryption key provisioning, backup and rotation.
- Legal classification, provider approval, privacy/DPIA and retention sign-off, safeguarding sign-off, and live cPanel deployment/restore verification remain external gates.

## Phase 6 and earlier phase boundary

Phase 6 implementation is merged and documented as complete, but production activation remains gated. Phase 3 WebAuthn/passkey authentication was deferred, and Phase 0 foundation-template/IP provenance was not conclusively established by a full source and chain-of-title audit. These are not silently reclassified as complete by Phase 7.
