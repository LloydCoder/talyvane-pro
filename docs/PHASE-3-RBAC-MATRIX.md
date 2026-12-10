# Phase 3 — Initial Role and Permission Matrix

This matrix is a design baseline. It is not a database seed or a grant of actual permissions. Every permission must be implemented as a named capability and tested at the route/service and object level.

## Roles and scope

| Role | Default scope | Permitted work | Explicit exclusions |
|---|---|---|---|
| Visitor | Public | Read approved public pages. | Any account, profile-private, verification, booking or operational data. |
| Client | Own account | Manage own account, saved items, own enquiries and permitted messages. | Other clients, companion private evidence, staff tools, agency records. |
| Companion | Own account/profile | Manage own profile/media requests, availability, own enquiries/bookings, privacy and safety actions. | Other companions' private records, verification evidence outside own status, client financial data. |
| Agency Manager | Assigned agency | Manage assigned agency staff and assigned companion operations. | Other agencies, global platform settings, restricted verification/safety evidence. |
| Agency Staff | Assigned agency and task | Perform explicitly assigned operational tasks. | Unassigned agency records, role grants, global export, evidence vault. |
| Concierge Operator | Assigned enquiries/bookings | Coordinate approved enquiries and operational details. | Credentials, raw identity evidence, unrelated agency data, provider configuration. |
| Verification Reviewer | Assigned verification case | Review assigned verification status/evidence and record a decision. | General client/companion messaging, finance, unrelated cases. |
| Safety Reviewer | Assigned safety case | Review assigned safety reports, escalate and record case outcomes. | General profile editing, finance, unrelated safety cases. |
| Finance Operator | Approved finance scope | View/record permitted private financial operations and reconciliation metadata. | Raw ID evidence, safety case content, credential management. |
| Content Editor | CMS content only | Draft/edit/review assigned public content. | User data, verification, bookings, payments, role management. |
| Support Operator | Time-limited assigned support case | View minimum account/support context needed for the case. | Bulk export, raw evidence, unrestricted messaging or impersonation. |
| Security Administrator | Security operations | Review authentication events, revoke sessions, respond to security incidents. | Raw identity evidence and safety case content unless separately approved. |
| Super Admin | Global platform configuration | Manage platform settings and approved administrative functions. | Automatic access to restricted evidence vault or confidential safety-case content. |
| Service Account | Named integration/task | Execute a single documented service purpose. | Interactive login, broad user browsing, privilege grants or unscoped exports. |

## Enforcement rules

- Roles are explicit assignments, not an implicit hierarchy.
- A user's effective permissions are constrained by role, resource ownership, agency assignment, case assignment, account status, jurisdiction and verification state.
- No permission is inferred from an email domain, profile badge, frontend route or submitted form field.
- Every protected operation re-evaluates access server-side.
- Resource identifiers are opaque but are not treated as access controls.
- Global administration does not imply evidence-vault access.
- Support access is time-limited, reason-coded and audited.
- Service accounts are non-interactive, narrowly scoped and rotated.

## Sensitive capabilities requiring step-up or dual control

| Capability | Minimum control |
|---|---|
| Grant/revoke privileged roles | MFA step-up, reason code, audit event; two-person approval for global privilege. |
| Read restricted identity evidence | Dedicated evidence permission, assigned case, time limit, reason code, access audit. |
| Read confidential safety report | Dedicated safety-case assignment and access audit. |
| Override verification result | Verification reviewer plus second approver; immutable decision history. |
| Override jurisdiction block | Legal/compliance approval and second approver; no admin-only override. |
| Bulk export confidential/restricted data | Explicit export permission, step-up MFA, two-person approval, purpose, expiry and audit. |
| Change provider credentials/configuration | Security/operations separation, step-up MFA, change record and rollback. |
| Disable MFA or recover privileged account | Break-glass workflow, dual approval, notify account owner, revoke sessions and review. |
| Delete account or alter retention hold | Privacy/compliance permission, reason code, hold check, audit and verified workflow. |

## Permission naming convention

Use stable machine identifiers such as:
- `account.read.self`
- `account.update.self`
- `session.revoke.self`
- `profile.read.assigned`
- `profile.update.own`
- `verification.case.read.assigned`
- `verification.decision.write.assigned`
- `safety.case.read.assigned`
- `finance.record.read.approved`
- `content.publish.assigned`
- `role.assignment.grant.scoped`
- `security.session.revoke.any`

The names are illustrative until the route and service inventory is approved. Avoid wildcard permissions such as `admin.*` for restricted data.
