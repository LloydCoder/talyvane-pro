# Repository Security Operations

## Automated checks

The security workflow runs Semgrep's PHP rules and Gitleaks over the full Git history. The PHP CI workflow runs lint and unit/database integration tests on PHP 8.5 and 8.6. These automated checks reduce risk; they are not a penetration test, independent audit, or ASVS certification.

## Required GitHub repository settings

The connected GitHub integration can create and inspect repository files and workflows, but it cannot administer the repository's branch protection or security settings. A repository owner must apply and verify these controls in GitHub Settings.

For the main branch, create a branch ruleset that:
- requires pull requests before merging;
- requires the PHP 8.5 and PHP 8.6 checks;
- requires Semgrep PHP security analysis and Gitleaks secret scanning;
- requires all review conversations to be resolved;
- blocks force pushes and branch deletion;
- restricts bypass permissions to the repository owner only.

For repository security:
- enable secret scanning alerts and push protection;
- enable private vulnerability reporting;
- review Dependabot alerts and security updates;
- keep GitHub Actions permissions read-only by default.

Do not mark a control enabled until its actual repository setting is verified.

## Incident response

If a secret is committed, revoke or rotate it first. Removing it from the latest tree does not invalidate the exposed credential and does not erase prior public Git history. Treat personal data and identity evidence as an incident; do not investigate by copying it into issues or logs.
