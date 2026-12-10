# IP Provenance & Reuse Register

**Status:** Updated — owner asserts ownership of the customised implementation; foundation-template and third-party rights remain to be evidenced  
**Review date:** 10 December 2026

## 1. Project rule

The Talyvane Pro codebase is being developed as an independent implementation. A functional requirement or publicly visible UX pattern may inform our own design, but this does not grant permission to copy the underlying source, text, imagery, brand identity, data or distinctive visual expression.

The project owner has explicitly declared that they own the complete customised V-Prive implementation, including images, profiles, content, locations, backend, Super Admin, PHP files and database, and that their developer built those customised components from the foundation template. This declaration is recorded as **owner-provided provenance evidence** and is the working ownership position for the customised deliverables. It has not yet been independently corroborated by contracts, assignments, invoices, source history or asset releases. The project owner has also identified Scent as associated with the original foundation template. Ownership of the customised deliverables must be distinguished from rights in the underlying template, any third-party packages/assets, and any personal data or likenesses. The public repository is owned on GitHub by `awilliam8911`; repository account ownership, commit authorship and legal copyright ownership are not interchangeable.

## 2. Initial provenance entries

| Asset / material | Known source | Current rights evidence | Decision |
|---|---|---|---|
| Customised V-Prive implementation (PHP, backend, Super Admin, database) | Owner says developer built the customised implementation from the foundation template | Owner's explicit ownership declaration; developer contract/assignment and commit-level mapping not yet reviewed | **Owner-claimed owned deliverables; provisionally eligible for reuse subject to chain-of-title and foundation-template carve-out review** |
| Customised images, profiles, content and location records | Owner says these were created/assembled for the customised implementation | Owner's explicit ownership declaration; individual image licences, releases, personal-data basis and source provenance not yet reviewed | **Owner-claimed owned content; verify each asset, likeness release and data-processing basis before migration/publication** |
| Original foundation template | Associated with Scent, as identified by owner | Template licence, purchase/commission agreement and permitted derivative/commercial uses not yet reviewed | **Conditional; identify exact template and verify licence/permission** |
| Developer-authored modifications | Owner says developer built the customised components | Developer agreement, IP assignment/work-for-hire terms and payment records not yet reviewed | **Owner-claimed deliverables; confirm contractual assignment or applicable ownership terms** |
| Original Velora/V-Prive brand, logo and trade dress | Original project / Scent relationship reported by owner | Ownership and usage permission not established | **Unresolved; do not transfer to Maison Privé without clearance** |
| Third-party packages, fonts, icons and embedded assets | Original repository and dependency sources | Per-component licence not reviewed | **Conditional; inventory and comply with each licence** |
| Original third-party libraries/assets | To be inventoried | Per-component licence not yet reviewed | Add only after licence and compatibility review |
| Benchmark website text, code, images and logos | XO Love, Dolls & Roses, 22 Burlington, Tryst and other references | Third-party material | Do not copy; use only high-level functional observations |
| Talyvane Pro / Maison Privé original code | New project repository | To be authored and recorded in this project | Project-owned only to the extent contributors assign/retain rights appropriately |
| New commissioned media | Future photographers/designers | Contract/release not yet collected | Do not publish until rights, model release and permitted uses are documented |

## 3. Evidence required to clear inherited material

For any material proposed for reuse, obtain:
1. Identity of the actual copyright owner(s) and all relevant contributors.
2. Written assignment, employment/contractor agreement or explicit licence covering modification, commercial use, sublicensing, distribution and white-label resale as applicable.
3. A file/commit-level map identifying the covered material.
4. Third-party asset and dependency licences, including any attribution, share-alike, non-commercial or redistribution restrictions.
5. Confirmation that profile content, images, personal data and customer/companion records are not being transferred without a lawful basis and appropriate consent.
6. Written permission for any brand, domain, logo or trade name that is not newly created.

A GitHub public repository is not a substitute for a licence. GitHub's licensing guidance explains that without a licence, default copyright law applies and others do not receive general rights to reproduce, distribute or create derivative works: https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/customizing-your-repository/licensing-a-repository

## 4. Required controls in this repository

- Maintain `THIRD_PARTY_NOTICES.md` before introducing external packages or assets.
- Maintain `docs/SOFTWARE_BILL_OF_MATERIALS.md` and generate a machine-readable SBOM at release.
- Maintain a contributor agreement or clear employment/contractor IP assignment for commissioned work.
- Preserve attribution and licence texts where required.
- Scan all commits and release archives for secrets and personal data.
- Do not commit production credentials, private keys, customer data, identity evidence, private gallery assets, logs or backups.
- Do not add a permissive or commercial licence to this repository until ownership of all included material is established.
- Keep public repository content limited to independently authored material whose rights are clear.

## 5. Status vocabulary

- **Cleared:** evidence supports the intended use.
- **Conditional:** permitted only within specified licence/contract terms.
- **Unresolved:** ownership, licence or scope is unclear.
- **Excluded:** not to be used in this project.
- **Newly authored:** created for Talyvane Pro with rights documented.

## 6. Current decision

All original V-Prive code, assets, content, database structures and data remain **unresolved or excluded**. The new platform may implement independently specified workflows and high-level UX patterns, but must not copy the original source or protected assets until the relevant rights are documented and reviewed.
