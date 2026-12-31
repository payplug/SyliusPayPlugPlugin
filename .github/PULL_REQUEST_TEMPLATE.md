## Description
<!-- Provide a clear summary of the changes and the problem it solves. -->
<!-- Include any relevant context or background information. -->
<!--
Changelog:
- A PR whose base is `develop` (next release 2.5.0 or later) or a `release/<version>` branch of 2.5.0 or later does not edit `CHANGELOG.md` or `CHANGELOG-technical.md`: the `delivery` skill generates the merchant lines (`CHANGELOG.md`) and the technical lines (`CHANGELOG-technical.md`) from the branch prefix and the commit title.
- Branch prefix: `feature/` gives a merchant `### Added` line; `fix/` and `hotfix/` give a merchant `### Fixed` line; `refactor/`, `release/` and any other prefix give a technical line.
- A PR carries one commit, with the same title as the PR, and is merged with *Squash and merge*, so that the commit ends with `(#NNN)`: `delivery` uses it to tie the line to the PR and its branch prefix. A rebase merge drops `(#NNN)`. The title keeps the `PRE-XXXX:` prefix: `delivery` removes it and the final `(#NNN)` from merchant lines only, technical lines keep the ticket. For `feature/`, `fix/` and `hotfix/` branches, the title must read for a merchant, in English, because it becomes the `CHANGELOG.md` line.
- A PR whose base is a `release/<version>` branch below 2.5.0 adds its line to `CHANGELOG.md` under the current top section, as before.
- A PR whose base is `master` (a hotfix of a published version) adds its line to `CHANGELOG.md` by hand, as before, whatever the version: `delivery` only delivers releases cut from `develop`, so it never generates the line of a hotfix published under its own tag. The line goes under the section of the hotfix version (`## [<version>] - Unreleased`, added above the top section when that one is already released). The release PR (`release/<version>` into `master`) is the exception: its changelog lines are the ones `delivery` committed.
- Ticket numbers never go in `CHANGELOG.md`: it is public and shipped in the package.
-->

**Motivation:**

**Related issue(s):** Closes #

---

## Type of Change
<!-- check the corresponding checkbox(es) with an "x" -->
- 🐛 Bug fix (non-breaking change that fixes an issue) [ ]
- ✨ New feature (non-breaking change that adds functionality) [ ]
- 💥 Breaking change (fix or feature that causes existing functionality to change and that could impact other libs) [ ]
- 🔧 Refactor (no functional changes, code improvement only) [ ]
- 📦 Dependency update [ ]
- 🔒 Security fix [ ]
- 📝 Documentation update [ ]

---

## Checklist
### Code Quality
- [ ] Code is linted and formatted
- [ ] No unnecessary commented-out code or debug logs
- [ ] No hardcoded values (use env variables or config)

### Testing
- [ ] Unit tests added / updated
- [ ] New/changed code is covered by tests — SonarCloud Quality Gate (coverage on new code) passes on the `sonarcloud` CI job

### Security & Ops
- [ ] No sensitive data or secrets introduced
- [ ] Logging and error handling are appropriate
