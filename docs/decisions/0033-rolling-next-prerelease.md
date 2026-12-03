# 0033. Publish a rolling next pre-release from main

Status: Accepted. Date: 2026-12-03.

## Context

Changes merged to `main` do not ship until the release-please Release PR merges and the maintainer approves the release. Users who want to test or follow `main` had no ready-to-install plugin zip.

Cutting a numbered pre-release (such as `v3.0.0-rc.1`, `v3.0.0-rc.2`) on every merge to `main` would clutter GitHub Releases, email release subscribers on every merge, and create permanent `v*` tags that cannot be deleted under the `release tags` ruleset. GitHub Actions workflow artifacts require a GitHub login, expire, and wrap the plugin zip inside another zip, which breaks WordPress's plugin uploader.

## Decision

Maintain a single rolling GitHub pre-release on the `next` tag, updated in place by the `next` job in `.github/workflows/release-please.yml`:

- **Trigger:** Runs on pushes to `main` that change plugin runtime files (`wp-updates-notifier.php`, `uninstall.php`, `LICENSE`, `includes/`, `modules/`, `assets/`, `languages/`), except Release PR merges (`release_created == 'true'`). Also supports a manual `workflow_dispatch` refresh on `main`.
- **Build-time version:** Stamps `<next-version>-dev.<YYYYMMDDHHMMSS>` into `wp-updates-notifier.php` (`Version` header and `SC_WPUN_VERSION`) and the generated `readme.txt` on the runner without committing to `main`, using the open Release PR's target version (or the next patch version when no Release PR is open) and the commit's UTC timestamp (`SOURCE_DATE_EPOCH`). Under PHP's `version_compare()`, this sorts above the last stable release and below the upcoming final release.
- **Stable asset names:** Publishes `wp-updates-notifier-next.zip`, its `.sha256`, its CycloneDX SBOM and its Sigstore attestation bundle (`.intoto.jsonl`), overwriting the previous assets in place.
- **Security boundary:** Runs unattended with `GITHUB_TOKEN`, never touches `RELEASE_SIGNING_KEY` or the release app token, never marks `next` as `Latest`, and uses a tag outside `refs/tags/v*` so `v*` release tags stay immutable and release-please ignores `next`. `wordpress-org.yml` also ignores pre-releases.
- **Lifecycle:** The `next` pre-release stays around after final releases ship and updates in place on the next runtime change.

## Consequences

- Good: users have one stable zip download that tracks `main`, with the same zip checks, secret scan and Sigstore attestations as a final release.
- Good: GitHub Releases stays uncluttered (at most one pre-release entry) and subscribers are not emailed on every merge.
- Good: final release security (`RELEASE_SIGNING_KEY`, maintainer approval, immutable `v*` tags, WordPress.org deploy) is unchanged.
- Bad: the `next` tag moves on each runtime change and is unsigned, so callers that need an immutable signed reference must use a `vX.Y.Z` release tag.

## Considered options

- **Numbered RC releases per merge (`v3.0.0-rc.N`).** Rejected because it spams GitHub Releases and subscribers, and the `v*` ruleset prevents pruning old RC tags.
- **GitHub Actions workflow artifacts.** Rejected because they require a GitHub login, expire and double-zip the plugin.
- **Delete `next` after each final release.** Rejected in favour of keeping the `next` pre-release around so its download link stays available continuously.

## References

- [#630](https://github.com/l3rady/wp-updates-notifier/issues/630): publish a rolling `next` pre-release zip from `main`.
- [0013. Make releases verifiable](0013-verifiable-release-artefacts.md): reproducible zips, SBOMs, attestations and signed `v*` release tags.
