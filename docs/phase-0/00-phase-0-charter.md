# Phase 0 — Product Discovery & Forensic Audit

**Project:** Talyvane Pro  
**Consumer product working name:** Maison Privé  
**Repository:** https://github.com/LloydCoder/talyvane-pro  
**Branch:** `phase-0/discovery-baseline`  
**Status:** In progress — evidence baseline started 10 December 2026

## Purpose

Establish an evidence-backed product, legal, operational, architectural and intellectual-property baseline before implementation. Phase 0 is documentation and investigation, not feature coding.

## Binding project decisions

- Build a clean, independent implementation in the public Talyvane Pro repository.
- Target native PHP, MySQL/MariaDB, HTML, CSS and JavaScript, deployable on Apache/cPanel shared hosting.
- Use a modular monolith and one canonical relational database. Do not require Node.js, Docker, Redis, AWS, a VPS or another cloud runtime.
- The platform is intended for lawful adult-only companionship and lifestyle services. All participants must be adults; participation is voluntary; consent is specific, ongoing and revocable.
- No public prices, rates, fees, deposits, monetary amounts, public checkout or public payment links. Commercial terms are communicated privately by authorised staff after enquiry and eligibility review.
- Payment methods and provider logos may be shown only after the business has verified legal permissibility, jurisdiction coverage, provider acceptance and official asset usage rights. A payment preference is not evidence that a provider permits the business model.
- Private profile introductions, membership and concierge workflows must be real operational capabilities, not decorative claims.
- No profile, identity, age, consent, availability, destination, service coverage, testimonial, review, award or business credential may be invented.
- Do not copy protected code, images, wording, branding, layouts, databases or private information from the original project or benchmark sites.
- Do not add a software licence to this repository until the project's own IP and third-party dependencies have been reviewed.

## Phase 0 workstreams

1. **Repository and source forensics:** inventory the original repository, history, branches, dependencies, database, tests, assets, runtime and deployment assumptions.
2. **IP provenance:** identify the rights holder(s), contributor chain, source-code ownership, assets, third-party licences, permissions, and unresolved material.
3. **Product discovery:** reconcile all previously supplied requirements into a versioned PRD, role map, workflows, acceptance criteria and exclusions.
4. **Legal and jurisdiction discovery:** create a country-by-country activation gate. No jurisdiction is assumed lawful or launch-ready merely because the website can be accessed there.
5. **Payment and commercial discovery:** map payment methods against legal scope, processor acceptable-use rules, business underwriting and country availability.
6. **Competitive UX research:** inspect public patterns from the named benchmark sites and translate them into original requirements without copying.
7. **Architecture and delivery planning:** confirm cPanel-compatible modular PHP/MySQL architecture, data boundaries, security, privacy, safeguarding, test strategy and deployment constraints.
8. **Risk and decision register:** assign owners, evidence, severity, status and release gates.

## Required Phase 0 outputs

- [ ] Source repository baseline and feature inventory
- [ ] IP provenance register and reuse decision for every source category
- [ ] Third-party notices / dependency and asset inventory plan
- [ ] Master product requirements and acceptance criteria
- [ ] User roles, permission model and end-to-end workflow map
- [ ] Legal/jurisdiction matrix and launch eligibility gates
- [ ] Payment-provider eligibility and private-payment policy
- [ ] Competitive benchmark report
- [ ] Target architecture and database design brief
- [ ] Privacy, safeguarding and security threat model
- [ ] Prioritised delivery backlog, estimates and phase exit criteria
- [ ] Phase 0 sign-off record

## Phase 0 exit criteria

Phase 0 is complete only when:
- Every source asset/code category is marked independently authored, licensed with evidence, permissioned, or excluded.
- Product requirements are internally consistent and traceable to acceptance tests.
- The initial launch jurisdictions and service scope have been reviewed by qualified local counsel or explicitly marked blocked.
- Payment methods are either approved for the exact business model and country or disabled.
- Core workflows, data classification, retention decisions and safeguarding escalation are specified.
- The architecture and deployment target are agreed.
- Open decisions have named decision owners and due dates.
- The user approves the Phase 1 engineering foundation.

## Evidence discipline

Use these labels in all audit records:
- **Verified:** directly checked in the current source or environment.
- **Documented claim:** stated in a repository document but not independently tested.
- **User-provided:** supplied by the project owner; evidence still may be required.
- **Assumption:** temporary planning input, not a product fact.
- **Unknown / blocked:** evidence is unavailable or a decision is pending.

A passing CI run is not a production acceptance test. A source-code control is not proof of host configuration. A public GitHub repository is not proof of an open-source licence or permission to reuse third-party material.

## Current state

The Talyvane Pro repository was verified as public, default branch `main`, with an initial commit and only a README at the time of the baseline check. A dedicated Phase 0 branch has been created. No application code has been added by this Phase 0 activity.
