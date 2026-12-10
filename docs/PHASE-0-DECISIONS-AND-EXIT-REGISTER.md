# Phase 0 Decisions, Risks and Exit Register

## Accepted working decisions
| ID | Decision | Status |
|---|---|---|
| D-001 | Talyvane Pro is independent engineering repo; Maison Privé is working brand | Founder direction |
| D-002 | Original Talyvane Pro work must be founder-owned | Mandatory |
| D-003 | No inherited template without documented rights | Mandatory |
| D-004 | No public rates, fees, deposits or payment links | Mandatory |
| D-005 | PHP + MySQL/MariaDB modular monolith, cPanel-first | Baseline |
| D-006 | One unified database and versioned migrations | Baseline |
| D-007 | Adult-only, consent-led, companion autonomy and safety | Mandatory |
| D-008 | Jurisdiction eligibility enforced in software | Mandatory |
| D-009 | Payment methods disabled until legal/provider approval | Mandatory |
| D-010 | No licence grant without founder approval | Mandatory |
| D-011 | Public repository visibility is founder-selected but exposes code to view/fork under GitHub terms | Accepted risk |
| D-012 | PHP 8.5 is primary compatibility baseline; 8.6 is forward-compatibility lane | Engineering baseline |
| D-013 | Phase 0 requirements baseline is closed; unresolved evidence remains release blockers | Phase gate |

## Open evidence and decisions
| ID | Item | Required evidence |
|---|---|---|
| O-001 | First launch country and subnational markets | Founder decision and local counsel |
| O-002 | Exact legal business model and service scope | Founder and specialist counsel |
| O-003 | Foundation template identity/licence | Purchase/licence records |
| O-004 | Historical developer IP assignment | Signed agreement |
| O-005 | Talyvane Pro contributor agreement | Counsel-reviewed assignment |
| O-006 | Repository visibility | Founder accepted public visibility; private remains safer for proprietary code |
| O-007 | Maison Privé trademark/domain | Clearance search |
| O-008 | Hosting PHP/MySQL support | Host verification |
| O-009 | Email, analytics, chat, age assurance, media processors | Vendor due diligence/contracts |
| O-010 | Payment provider | Written approval |
| O-011 | Retention/lawful bases | Privacy counsel and DPIA |
| O-012 | Marketplace/agency/referral/concierge classification | Legal analysis |
| O-013 | Historical source file-level audit | Access to full source archive/repository and evidence of licence/assignment |

## High risks
R-001 IP contamination: exclude unknown template/media; independent build.
R-002 Legal scope: actual platform conduct may be regulated/prohibited; require counsel matrix and fail-closed controls.
R-003 Payment termination/frozen funds: require written approval; never misrepresent business or evade controls.
R-004 Safety harm: coercion, trafficking, stalking, underage participation, non-consensual media; safeguarding and escalation.
R-005 Sensitive data exposure: minimise, segregate, restrict, retain briefly and audit.
R-006 Public repository exposure: GitHub's current terms grant users a nonexclusive right to view and fork public repository content; changing to private later does not retract existing forks or local copies. Keep secrets and sensitive assets out of GitHub.
R-007 Shared-host limitations: environment and staging acceptance tests.
R-008 False verification claims: evidence-backed state machines.
R-009 Media withdrawal failure: propagate takedowns through derivatives/caches/search feeds.
R-010 Scope creep: phased delivery and explicit acceptance.

## Phase 0 closure statement
The Phase 0 discovery and specification deliverables are complete as an engineering baseline: product scope, user-facing requirements, admin capabilities, design direction, architecture constraints, data principles, legal/payment gates, privacy/safeguarding, security baseline, IP provenance controls, benchmark rules, risks and Phase 1 entry plan are documented.

This closure is not a legal opinion, IP chain-of-title certification, full audit of the historical V-Prive repository, approval to operate in any country, provider underwriting approval, or production-readiness sign-off. The historical implementation and media remain excluded from the new repository until their provenance and rights are established. Phase 1 may proceed with independent work; public launch and payment activation remain blocked by unresolved legal, IP, privacy and provider gates.
