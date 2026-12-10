# Initial Risk & Decision Register

**Date:** 10 December 2026  
**Status:** Open; owners and target dates to be assigned at Phase 0 review

## 1. Risks

| ID | Risk | Severity | Current status | Required action / exit evidence |
|---|---|---|---|---|
| R-001 | Foundation-template licence and derivative-use scope unresolved | Critical | Open | Identify template and verify modification, commercial use, redistribution and white-label rights |
| R-002 | Original repository has no root LICENSE | High | Verified | Treat as no declared open-source licence; assess owner-claimed commissioned work and foundation rights separately |
| R-003 | Developer-authored modifications need contract/assignment evidence | High | Open | Review developer agreement, invoices and IP assignment; map files/commits |
| R-004 | Owner-claimed images, profiles, content and locations need asset-level rights/privacy checks | Critical | Open | Verify image/model releases, third-party licences and lawful personal-data basis before migration/publication |
| R-005 | International adult-service legality differs by country and activity | Critical | Open | Legal matrix and qualified local review before activation |
| R-006 | Payment providers may prohibit or restrict the actual business model | Critical | Open | Written provider approval; disable unapproved methods |
| R-007 | Adult/identity verification and consent may be inadequate if reduced to a checkbox | Critical | Open | Document proportionate verification, evidence scope, access, expiry and withdrawal |
| R-008 | Sensitive identity, location, health/safety or client records may be over-collected | High | Open | Data map, minimisation, privacy impact assessment, retention and restricted storage |
| R-009 | Companion safety incidents, coercion or trafficking may not be escalated effectively | Critical | Open | Safeguarding protocol, confidential reporting, trained reviewers and escalation contacts |
| R-010 | Public pricing or payment instructions could leak through metadata/API/CMS | High | Open | Public-content schema controls and automated leak tests |
| R-011 | cPanel host may lack required PHP extensions, private paths or cron capability | High | Open | Compatibility matrix and staging acceptance |
| R-012 | A green source CI run may be mistaken for production readiness | High | Open | Separate source, staging, legal and release sign-offs |
| R-013 | Historical source audit docs contain stale/conflicting requirements | Medium | Verified | Reconcile against current user requirements; never blindly port old business rules |
| R-014 | Public repo may expose secrets, private data or unlicensed material | High | Open | Secret scan, history review, asset review and release gate |
| R-015 | Payment logos could imply provider acceptance that has not been granted | High | Open | Render only approved logos after provider/jurisdiction record is active |

## 2. Decisions already established

- Public repository: `LloydCoder/talyvane-pro`.
- Product/repository engineering name: Talyvane Pro.
- Consumer brand working name: Maison Privé.
- Independent implementation; do not blindly copy or rename original source.
- PHP + MySQL/MariaDB; cPanel-compatible shared-hosting target.
- Unified relational database and canonical `database.sql` generated from versioned migrations.
- Public no-pricing and no-public-checkout policy.
- Private enquiry and concierge workflow.
- Adult-only, voluntary, consent-led and lawful scope.
- Companion safety, privacy, verification and media rights are core requirements.
- No public address unless legally required and explicitly approved.
- Payment methods/logos remain disabled until legal and provider approval.
- No licence file until IP provenance and third-party rights are reviewed.

## 3. Open decisions requiring owner input

1. Which legal entity will own and operate Maison Privé?
2. Which country/city is the first launch market?
3. Which lawful companionship-only service categories will be enabled at launch?
4. What is the actual companion relationship model (independent, agency-represented, employee/contractor, referral-only), and how will local law classify it?
5. Which official domains and contact channels will be used?
6. Is membership in the initial release, and what exact benefits can operations fulfil?
7. Which payment methods, if any, receive written legal/provider approval?
8. What data is strictly necessary for screening and what approved verification provider/process will be used?
9. What is the approved retention schedule and privacy contact?
10. Which foundation template was used, and what do its licence/contract and developer agreement permit regarding reuse, modification, commercial distribution and white-label resale?

## 4. Phase 0 status

**Not complete.** Repository and requirements baselines have been started. IP chain-of-title, full source inventory, legal review, payment provider approvals, detailed workflow validation and authorised staging tests remain open.
