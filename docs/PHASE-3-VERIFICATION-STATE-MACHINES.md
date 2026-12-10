# Phase 3 — Identity and Verification State Machines

The following state machines are separate by design. A transition in one does not automatically transition another. State changes are server-side, validated, time-stamped, attributable and recorded in an append-only event history.

## Account lifecycle

```mermaid
stateDiagram-v2
    [*] --> INVITED
    [*] --> PENDING_EMAIL
    INVITED --> PENDING_EMAIL: invite accepted
    PENDING_EMAIL --> ACTIVE: email ownership confirmed
    ACTIVE --> LOCKED: risk response
    LOCKED --> ACTIVE: controlled recovery
    ACTIVE --> SUSPENDED: policy or safety decision
    LOCKED --> SUSPENDED: review
    SUSPENDED --> ACTIVE: authorised reinstatement
    ACTIVE --> DISABLED: user or operator action
    SUSPENDED --> DISABLED: authorised closure
    DISABLED --> DELETION_PENDING: valid erasure request
    ACTIVE --> DELETION_PENDING: valid erasure request
    DELETION_PENDING --> DELETED: retention and hold checks complete
```

`LOCKED` is a temporary security state, not a permanent penalty. Account state does not imply age or identity status.

## Age assurance

```mermaid
stateDiagram-v2
    [*] --> NOT_STARTED
    NOT_STARTED --> PENDING: server initiates check
    PENDING --> PASSED: verified adult assertion
    PENDING --> FAILED: underage or invalid result
    PENDING --> NEEDS_REVIEW: inconclusive or disputed result
    NEEDS_REVIEW --> PASSED: authorised review
    NEEDS_REVIEW --> FAILED: authorised review
    PASSED --> EXPIRED: expiry reached
    PASSED --> REVOKED: provider or compliance revocation
    FAILED --> PENDING: approved retry or appeal
    EXPIRED --> PENDING: new check required
    REVOKED --> PENDING: authorised new check
```

A required age state must be `PASSED` and unexpired. `PENDING`, `FAILED`, `NEEDS_REVIEW`, `EXPIRED`, `REVOKED` and `NOT_STARTED` deny the protected action.

## Identity proofing

```mermaid
stateDiagram-v2
    [*] --> NOT_STARTED
    NOT_STARTED --> PENDING: proofing initiated
    PENDING --> PASSED: identity assertion accepted
    PENDING --> FAILED: invalid or rejected
    PENDING --> NEEDS_REVIEW: ambiguous result
    NEEDS_REVIEW --> PASSED: authorised human review
    NEEDS_REVIEW --> FAILED: authorised human review
    PASSED --> EXPIRED: evidence or assertion expires
    PASSED --> REVOKED: revocation or dispute
    FAILED --> PENDING: permitted retry
    EXPIRED --> PENDING: re-proof
    REVOKED --> PENDING: approved re-proof
```

Identity proofing is required only for defined roles/actions and does not replace age assurance.

## Profile ownership

```mermaid
stateDiagram-v2
    [*] --> UNCLAIMED
    UNCLAIMED --> PENDING: ownership request
    PENDING --> CONFIRMED: evidence and review pass
    PENDING --> DISPUTED: competing claim
    CONFIRMED --> DISPUTED: credible ownership dispute
    CONFIRMED --> REVOKED: authority withdrawn or invalidated
    DISPUTED --> CONFIRMED: adjudicated in favour
    DISPUTED --> REVOKED: claim rejected
    REVOKED --> PENDING: new claim with fresh evidence
```

## Media publication permission

```mermaid
stateDiagram-v2
    [*] --> NOT_GRANTED
    NOT_GRANTED --> ACTIVE: explicit scoped permission
    ACTIVE --> WITHDRAWN: companion withdraws permission
    ACTIVE --> EXPIRED: permission expires
    ACTIVE --> SUSPENDED: moderation or legal hold
    SUSPENDED --> ACTIVE: reinstated after review
    SUSPENDED --> WITHDRAWN: withdrawal confirmed
    EXPIRED --> ACTIVE: fresh permission granted
    WITHDRAWN --> ACTIVE: fresh explicit permission
```

Publication requires current profile ownership, active asset-specific permission, moderation approval and jurisdiction eligibility. Withdrawal must invalidate public renditions, caches, feeds and derivatives.

## Session lifecycle

```mermaid
stateDiagram-v2
    [*] --> ANONYMOUS
    ANONYMOUS --> AUTHENTICATED: credentials verified and session rotated
    AUTHENTICATED --> STEP_UP_REQUIRED: sensitive operation requested
    STEP_UP_REQUIRED --> AUTHENTICATED: fresh MFA completed
    AUTHENTICATED --> REVOKED: logout, compromise or account state change
    AUTHENTICATED --> IDLE_EXPIRED: idle timeout
    AUTHENTICATED --> ABSOLUTE_EXPIRED: absolute timeout
    STEP_UP_REQUIRED --> REVOKED: failed or abandoned risk flow
    REVOKED --> [*]
    IDLE_EXPIRED --> [*]
    ABSOLUTE_EXPIRED --> [*]
```

## Invariants

- No state is inferred from a profile badge or UI.
- No state change is accepted from a client-submitted status value.
- A provider result is bound to the correct user, case, purpose and jurisdiction.
- Expiration and revocation are checked at request time, not only when the user logs in.
- A manual override requires named authority, reason and audit event.
- Event history is append-only; corrections are new events, not destructive edits.
