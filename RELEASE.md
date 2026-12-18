# Release Process

Upon releasing a new version there are checks and updates to be made:
* Update plugin's version inside `src/PayPlugSyliusPayPlugPlugin.php`
* Release below 2.5.0: ensure that the `CHANGELOG.md` is up to date with the changes made, and that the date of the release version is updated in `CHANGELOG.md`
* Release 2.5.0 or later: do not write the changelog by hand, except for a hotfix released from `master`, whose PR writes its line in `CHANGELOG.md`. The `delivery` skill generates `CHANGELOG.md` (merchant) and `CHANGELOG-technical.md` (technical, with ticket numbers) on `release/<version>` from the merged PRs. Check the result, and replace `Unreleased` by the release date in the `## [<version>]` heading of `CHANGELOG.md` when the release is promoted. What each PR does with the changelog, by base branch (`develop`, `release/<version>`, `master`), is in `.github/PULL_REQUEST_TEMPLATE.md`
