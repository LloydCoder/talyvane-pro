# Phase 0 Forensic Research Log

Research cut-off: 10 December 2026. This is an engineering issue-spotting log, not legal advice or a complete source-code audit.

## Evidence method
Primary sources were preferred: official legislation, regulator guidance, standards bodies, vendor policy pages and GitHub documentation. Search results were cross-checked against accessible official pages where possible. Any conclusion dependent on facts, territorial scope, account underwriting or an unavailable original source is marked unresolved.

## Repository and IP findings
- Repository observed: `LloydCoder/talyvane-pro`; default branch `main`; repository visibility observed as public through the connected GitHub repository metadata.
- Current working tree at the start of this Phase 0 continuation consisted of a README only. Eight Phase 0 docs were then added and fetched back successfully.
- GitHub's Terms of Service (effective 27 April 2026) state that public repository content may be viewed and forked by other GitHub users, with a nonexclusive worldwide licence for those platform functions. GitHub's repository licensing guidance says no licence is required, but default copyright law applies; public repository users still have platform-level view/fork permissions. Changing public to private later does not remove existing public forks or local copies.
- Therefore public visibility does not transfer ownership, but is not an exclusive-access mechanism. Founder has previously requested public visibility; this decision is preserved as an accepted risk. No licence file is added.
- The original V-Prive repository and staging/production URLs are historical references. The connected GitHub account search did not surface the original repository as an accessible installed repository. No file-level inspection of its source tree, commits, migrations, asset metadata or developer contribution history was possible in this pass. This limitation must not be represented as a completed forensic source audit.
- Founder declares ownership of the customised legacy implementation and assets. Record as founder-declared until the developer agreement, foundation-template licence and item-level asset rights are examined.

Official references:
- GitHub Terms of Service: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
- GitHub repository licensing: https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/customizing-your-repository/licensing-a-repository
- GitHub visibility changes: https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/managing-repository-settings/setting-repository-visibility

## Privacy and regulatory findings
- Nigeria Data Protection Act 2023 applies to personal-data processing within its material/territorial scope, including specified processing connected to Nigeria and data subjects in Nigeria.
- NDPC NDP Act-GAID 2025 elaborates principles, lawful bases, consent and withdrawal, privacy notices, DPIAs, data-processing agreements, data-subject rights, breach notification, cross-border transfers and controller/processor governance.
- Product design must not presume every data activity relies on consent. Each purpose needs a documented lawful basis. Consent must be recorded and withdrawable where relied upon. High-risk identity, age, sensitive-data and location processing requires a DPIA assessment before implementation/launch.
- Whether major-importance registration, audit returns, DPO designation or other specific obligations apply must be assessed against the entity, processing scale/type and current NDPC rules.

Official references:
- Nigeria Data Protection Act 2023: https://ndpc.gov.ng/wp-content/uploads/2024/03/Nigeria_Data_Protection_Act_2023.pdf
- NDPC GAID 2025: https://ndpc.gov.ng/wp-content/uploads/2025/07/NDP-ACT-GAID-2025-MARCH-20TH.pdf

## International operating-model issue spotting
- UK Sexual Offences Act 2003 sections 52–54 include offences related to causing/inciting prostitution for gain and controlling activities relating to prostitution for gain. The actual activities, benefit, control and territorial application require UK legal analysis.
- EU Digital Services Act Article 30 contains trader-traceability duties for online platforms that allow consumers to conclude distance contracts with traders, subject to its scope and exceptions. Whether the product falls within that category must be assessed from actual contractual and platform flows.
- No launch market has been selected. No jurisdiction is marked approved.

Official references:
- UK Sexual Offences Act 2003: https://www.legislation.gov.uk/ukpga/2003/42
- EU Digital Services Act: https://eur-lex.europa.eu/eli/reg/2022/2065/oj/eng

## Payment policy findings
- Stripe's official restricted-business FAQ expressly identifies escort services among sexually related services and states it cannot currently work with businesses offering adult content or services. No integration or logo should be enabled without explicit written approval for the exact model and territory.
- PayPal's US Acceptable Use Policy identifies certain sexually oriented materials/services as prohibited and lists some mature-audience and online dating activities as jurisdiction-sensitive/restricted or approval-dependent. This US page is not global eligibility evidence. No integration or logo should be enabled without exact-market written approval.
- Zelle, card acquiring, bank transfer and crypto rails are not presumed eligible. No misclassification, transaction routing through another merchant or policy evasion is permitted.

Official references:
- Stripe FAQ: https://support.stripe.com/questions/prohibited-and-restricted-businesses-list-faqs
- PayPal US AUP: https://www.paypal.com/us/legalhub/acceptableuse-full

## Security and technology findings
- OWASP ASVS 5.0.0 is the stable application security verification release. OWASP Top 10 2025 is the current awareness taxonomy. Use ASVS requirements for testable controls; do not claim certification.
- PHP 8.6.0 was released 19 November 2026; PHP 8.5 remains actively supported. PHP 8.4 active support ends 31 December 2026.
- cPanel EasyApache 4 PHP availability varies by OS. Its published table lists PHP 8.5 as available/supported on several current OS families, but not all. A specific hosting account must be tested.
- Decision: PHP 8.5 is the baseline target for the initial cPanel-compatible release; PHP 8.6 is a forward-compatibility lane. Do not depend on PHP 8.6-only syntax until actual host support is verified.

Official references:
- OWASP ASVS: https://asvs.owasp.org/
- OWASP Top 10: https://owasp.org/projects/top-ten
- PHP supported versions: https://www.php.net/supported-versions.php
- PHP releases: https://www.php.net/releases/
- cPanel PHP versions: https://support.cpanel.net/hc/en-us/articles/4412144152855-What-versions-of-PHP-does-cpanel-support

## Phase 0 outcome
Engineering discovery and specification are sufficiently complete to start Phase 1. Evidence-dependent legal, IP, hosting and provider decisions remain release gates. The legacy V-Prive implementation is not copied or declared cleared for reuse.
