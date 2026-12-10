# Contributing

## Before contributing

- Obtain written contributor terms assigning project-specific transferable intellectual-property rights to the founder/designated owner, to the extent permitted by applicable law.
- Disclose pre-existing code and every third-party dependency, font, image, dataset or other asset before adding it.
- Do not import historical V-Prive template/source/assets unless the provenance register records the rights that permit the intended use.
- Do not add a project licence or grant redistribution rights without owner approval.

## Engineering rules

- Work on a feature branch and submit a focused pull request.
- Write a failing test before implementing new behavior; then make it pass and refactor.
- Run `make verify` before requesting review.
- Never disable, skip or weaken tests to obtain a green build.
- Keep application source outside the public document root.
- Do not commit secrets, personal data, identity evidence, private media, logs, database dumps or production configuration.
- Every sensitive state transition must consider authorization, audit, privacy, safeguarding and rollback.

## Review checklist

- [ ] Requirements and acceptance criteria are explicit.
- [ ] Tests cover positive, negative and authorization cases.
- [ ] PHP syntax checks and test suite pass.
- [ ] No secrets or unapproved third-party material are included.
- [ ] Data minimisation, retention, access logging and deletion effects are reviewed.
- [ ] cPanel/shared-host constraints are respected.
- [ ] Documentation and migration/rollback notes are updated where applicable.
