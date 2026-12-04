# Releases

Merging to `main` changes no committed version. [release-please](https://github.com/googleapis/release-please) keeps one **Release PR** open that collects the next version and the `CHANGELOG.md` entry from the commit messages: `fix` is a patch, `feat` a minor, and `!` with a `BREAKING CHANGE:` footer a major (`docs`, `chore`, `build`, `ci`, `test` and `style` do not release by themselves). To force a version, add a `Release-As: X.Y.Z` footer to a commit. The workflow also sets the copyright year on the Release PR's branch.

To let people install a build that follows `main` without cutting a new release on every merge, pushes to `main` that change plugin runtime files update a single rolling GitHub pre-release on the `next` tag (see [Rolling pre-release (`next`)](#rolling-pre-release-next) below). Only final releases reach WordPress.org.

The commit rules are in [CONTRIBUTING.md](https://github.com/l3rady/wp-updates-notifier/blob/main/CONTRIBUTING.md).

## Before merging the Release PR

Rehearse the release, then run the rest on your machine. CI runs none of those `make` targets, for the reason given.

1. **Rehearse the release** (below). It builds and signs a throwaway tag and dry-runs the WordPress.org deploy, so problems show before they cost a release. Read the `svn status` list at the end of the log.
2. **`make dast` and `make dast-ms`** (about 11 minutes each, Docker only). OWASP ZAP over a throwaway copy of the site, then of a multisite in the network admin. CI does not run it because the active scan alone takes about 10 minutes. Each must finish with no Medium or High alerts. The report is in `security-reports/zap-report.html`; run them one after the other, as each overwrites it. See [Security checks](security-checks.md#dynamic-security-scan).
3. **`make mutation`** (about 35 minutes, Docker only). It shows whether the tests would notice a wrong change, and CI does not run it because it takes over 45 minutes on a GitHub runner. It must pass the floors in `infection.json5`. Read the surviving mutants in `build/infection/infection.log` and add tests for the ones that matter. See [Mutation testing](testing.md#mutation-testing).
4. **`make e2e-upgrade`** (about 1 minute, Docker and the network). It installs the real 1.6.0 from WordPress.org, so CI does not run it. It updates 1.6.0 to the zip of `make dist` (a copy with the Version header set to 2.0.0; the repository's header is not touched) with WP-CLI, from the Plugins screen and as a background auto-update. Each time the plugin must be left deactivated at 2.0.0 with no PHP fatal error, and activating it again must keep the settings (the email channel, the Slack channel delivering, the check scheduled, mail sent to the migrated address). Run it when `main` changes the plugin's main file, the migration or the activation. See [Upgrade from 1.6.0](testing.md#upgrade-from-160).
   Also run **`make e2e-upgrade-ms`** (about 2 minutes, the network too): it updates the real 2.0.0 on a multisite, network-activated and activated per site, and checks the data moves to the network. See [Upgrade from 2.0.0 on a multisite](testing.md#upgrade-from-200-on-a-multisite).
5. **`make screenshots`** (about 30 seconds, Docker only). Regenerate the WordPress.org screenshots, look at the seven files `.wordpress-org/screenshot-1.png` to `screenshot-7.png`, and commit them if the settings screens or the email changed. Check that the captions in `.wordpress-org/readme/template.txt` still match. They are uploaded with the other assets, not with the zip, and CI does not run it. See [Screenshots](testing.md#screenshots).
6. **`make blueprint-smoke`** (about 2 minutes, Docker and the network). It runs the generated Live Preview blueprint in WordPress Playground with the zip of `make dist` and checks the demo in a browser. It fails if Playground or the plugin changed in a way that breaks the demo. CI does not run it because it needs the network. See [Packaging](packaging.md#the-live-preview-blueprint).

## What the release does

Merging the Release PR creates a draft GitHub release. The `release` job then waits for the maintainer's approval in the `release` environment. It builds the zip, its `.sha256` and an SBOM, attests the zip, creates the signed `vX.Y.Z` tag, uploads the assets and publishes the release. See [Packaging](packaging.md) for how the zip, the readme, the blueprint and the WordPress.org assets are made and checked.

Publishing starts the `wordpress-org` workflow, which waits for approval in the `wordpress-org` environment (it holds `SVN_USERNAME` and `SVN_PASSWORD` and accepts only `v*` tags). It downloads the published zip, checks its `.sha256` and attestation, and deploys exactly those files to SVN `trunk` and `tags/X.Y.Z`, with `build/wporg-assets/` as `assets/`.

Only a release reaches WordPress.org: nothing merged to `main` and no pre-release is deployed, so a `Tested up to` bump or a new screenshot ships with the next release (a patch release, if it can't wait).

Don't merge anything to `main` between merging the Release PR and the release being published: until then there is no tag, so release-please can't see the release and would open a Release PR that repeats it. If that happens, run the workflow by hand (Actions, release-please, Run workflow) after publishing to rebuild the Release PR.

## Rolling pre-release (`next`)

Whenever a push to `main` changes plugin runtime files (`wp-updates-notifier.php`, `uninstall.php`, `LICENSE`, `includes/`, `modules/`, `assets/`, or `languages/`) and is not itself a Release PR merge, the `next` job in `.github/workflows/release-please.yml` updates a single GitHub pre-release in place on tag `next`.

- **Version:** `bin/next-version.sh --stamp` sets the plugin header and `SC_WPUN_VERSION` on the runner (never committed to `main`) to `<next-version>-dev.<YYYYMMDDHHMMSS>`, using the open Release PR's target version (or the next patch version when no Release PR is open) and the commit timestamp in UTC (`SOURCE_DATE_EPOCH`). PHP's `version_compare()` sorts this above the last stable release and below the upcoming final release.
- **Assets:** `wp-updates-notifier-next.zip` (checked with `make check-headers`, `make dist-check` and `make secrets-zip-scan`), its `.sha256`, its CycloneDX SBOM (`wp-updates-notifier-next.cdx.json`) and its Sigstore attestation bundle (`wp-updates-notifier-next.zip.intoto.jsonl`). Fixed asset names give users one stable download path (`releases/download/next/wp-updates-notifier-next.zip` on GitHub) and overwrite the previous build in place.
- **Tag and security boundary:** The `next` tag is outside `refs/tags/v*` so the `release tags` ruleset keeps `v*` release tags immutable and release-please ignores `next`. The job runs unattended with `GITHUB_TOKEN`, never touches `RELEASE_SIGNING_KEY` or the release app token, and never marks `next` as `Latest`. Events from `GITHUB_TOKEN` start no other workflows, and `wordpress-org.yml` and `docs.yml` also ignore pre-releases.
- **Lifecycle:** The `next` pre-release stays around after a final release ships and is updated in place on the next runtime change to `main`.
- **Manual refresh:** Run the `release-please` workflow by hand on `main` with **next** ticked to rebuild and update the `next` pre-release immediately without waiting for a runtime commit.

See [0033. Publish a rolling next pre-release from main](../decisions/0033-rolling-next-prerelease.md).

## Rehearsing a release

Run the release-please workflow by hand with **rehearse** ticked to try the release without releasing. The release job also waits for approval in the `release` environment. It builds and signs a throwaway tag on the runner, then stops before anything is attested, pushed or published.

The `wordpress-org-rehearsal` job then deploys the zip it built as a dry run, with no credentials (the SVN checkout is anonymous): the log ends with the `svn status` of trunk, the new tag and `assets/`, and nothing is committed. Rehearse before each release and read that list.

## When a release fails

If the release job fails, use **Re-run failed jobs**, not "Re-run all jobs": re-running release-please finds nothing new to release, and the release job is skipped. Every step after the tag push is safe to repeat, and a tag that is already pushed is checked, not created again.

If the `wordpress-org` workflow fails, re-run it: it deploys the same attested zip, and stops without changes when SVN already has `tags/X.Y.Z`.

## Environments and secrets

The `release` environment is limited to `main`, needs the maintainer's approval and holds:

- the secret `RELEASE_SIGNING_KEY`: a dedicated ed25519 SSH key with no passphrase (and LF line endings);
- the variables `RELEASE_TAGGER_NAME` and `RELEASE_TAGGER_EMAIL`: the email must be a verified email on the GitHub account where the public key is registered as a **signing** key, or GitHub won't show the tag as Verified.

The public key goes in `.github/release-signers` as `<RELEASE_TAGGER_EMAIL> namespaces="git" ssh-ed25519 AAAA…`.

The release app's private key, the secret `RELEASE_APP_PRIVATE_KEY`, is stored in two environments, because two jobs use it. The `release` environment above holds it for the `release` job. The `release-please` environment holds it for the `release-please` job: it is limited to `main` and has no required reviewers, so that job runs unattended on every push to `main`. The `release-please` job can't use `release`, which waits for approval. The variable `RELEASE_APP_CLIENT_ID` is a repository variable.
