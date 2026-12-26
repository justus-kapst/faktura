# Contributing

## Branches

| Branch | Purpose |
| --- | --- |
| `develop` | Default branch. All work is merged here first. |
| `main` | Released code only. Every commit on `main` is a release (or a hotfix). |
| `feature/…`, `fix/…`, `chore/…` | Short-lived branches, created from `develop`. |

Both `main` and `develop` are protected: no force pushes, no deletion, changes
only through pull requests, and the test jobs (`php`, `integration`,
`frontend`) must pass before merging.

## Day-to-day work

1. Branch from `develop`: `git switch -c feature/my-change origin/develop`.
2. Open a pull request against `develop`.
3. Add a line to `CHANGELOG.md` under `## [Unreleased]`, see
   [Changelog](#changelog).
4. Merge with **Squash and merge** once CI is green.

## Changelog

The section of a version is also its text on GitHub and in the App Store, so
it has to be quick to read:

- Sections as in [Keep a Changelog](https://keepachangelog.com/en/1.1.0/):
  Added, Changed, Fixed, Removed, Security.
- One short line per change (about 100 characters at most): the area, a colon,
  what changed, and the number of the pull request, for example
  `- Invoices: write off uncollectible invoices (#219)`. Add `(AT)` or `(DE)`
  if it only concerns one country.
- One line for changes that belong together. Leave out what users do not
  notice, such as tests and refactoring.
- No legal references, no examples, and no description of the old behaviour.
  These belong in the pull request or in `docs/`.
- No quotation marks around the names of buttons and fields.
- Only if users have to do something: a list **Please note when updating** at
  the top, with one or two short sentences per point. Longer explanations go
  to a page in `docs/`, linked with its full address (`https://…`), because
  Nextcloud drops relative links.

## Security reports

Please report vulnerabilities privately, not in an issue or pull request:
[Report a vulnerability](https://github.com/k-fischer/faktura/security/advisories/new).
Reports and proposed fixes are listed under **Security → Advisories**. Until
they are published, only the people involved can see them.

## Releases

A release moves `develop` into `main`:

1. On a branch from `develop` (e.g. `release/x.y.z`), set the version in
   `appinfo/info.xml` and move the CHANGELOG entries from "Unreleased" to a
   section `## [x.y.z] - YYYY-MM-DD`. Merge it into `develop` (squash).
2. Open a pull request from `develop` to `main` titled `Release x.y.z`.
3. Merge it with **Create a merge commit** (not squash), so that `develop`
   stays an ancestor of `main` and the next release has no conflicts.
4. Tag the merge commit on `main` and push the tag:
   `git fetch origin main && git tag vx.y.z origin/main && git push origin vx.y.z`.
5. The workflow `.github/workflows/release.yml` builds
   `faktura-x.y.z.tar.gz`, installs it into fresh Nextcloud 35 and 34,
   updates from the previous release and publishes the GitHub release
   (0.x versions as pre-release).
6. Then `.github/workflows/appstore.yml` signs the release for the Nextcloud
   App Store (`appinfo/signature.json` via `occ integrity:sign-app`, plus a
   SHA-512 signature of the tarball), replaces the tarball in the GitHub
   release with the signed one and publishes it in the App Store. It needs
   the repository secrets `APP_PRIVATE_KEY`, `APP_CERTIFICATE` and
   `APPSTORE_TOKEN`. To (re)publish an existing tag by hand: Actions →
   App Store → Run workflow.

Versions follow [Semantic Versioning](https://semver.org/).

## Hotfixes

An urgent fix for a released version can branch from `main` (`fix/…`) and be
merged into `main` with its own version bump and tag, as above. Afterwards
merge `main` back into `develop` (pull request `main` → `develop`, merge
commit) so the fix is not lost.
