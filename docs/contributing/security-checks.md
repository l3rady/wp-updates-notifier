# Security checks

The things the PHP tests cannot see are checked by scanners: the workflows, committed secrets, vulnerable dependencies, unsafe code patterns and the running site. They need only Docker. Run `make security` before opening a pull request.

The rules for suppressions, baselines, pinned tools and adding a new tool are in [CONTRIBUTING.md](https://github.com/l3rady/wp-updates-notifier/blob/main/CONTRIBUTING.md). This page is how to run the checks and what each one covers.

```sh
make security                    # every check below: run it before a pull request
make check-workflows             # actionlint (with shellcheck) and zizmor over .github/workflows/
make secrets                     # gitleaks over the git history, the working tree and the built zip
make audit                       # composer audit and OSV-Scanner over every lockfile
make sast                        # Semgrep with the rules in .semgrep/, and the suppression checks
make taint                       # Psalm taint analysis
make audit-images                # Trivy over docker/ and the built image (reports only, not in make security)
make test-wp ARGS="--group security"   # just the security tests
```

Reports go to `security-reports/` (gitignored).

## What each check covers

`make security` runs the first five checks below, and each is also a job in `.github/workflows/security.yml`:

| Target | Tool | What it checks | CI job |
| --- | --- | --- | --- |
| `make check-workflows` | actionlint (with shellcheck), zizmor | The workflows in `.github/workflows/` | `workflows` |
| `make secrets` | gitleaks | The git history, the working tree and the built zip | `secrets` |
| `make audit` | composer audit, OSV-Scanner | Known vulnerabilities in every lockfile | `dependencies` |
| `make sast` | Semgrep, with the rules in `.semgrep/` | The plugin code, with tests for the rules, plus a check that every suppression gives a reason | `sast` |
| `make taint` | Psalm | Untrusted data reaching output, mail, URLs or SQL without escaping (taint analysis from untrusted sources to unsafe output) | `taint` |

CI also runs these, outside `make security`:

- **Dependency review** on pull requests: new dependencies must have no known vulnerabilities and a licence on the allowlist.
- **Trivy** over the images (`make audit-images`): on `main` and weekly, report only.
- **OpenSSF Scorecard** (`scorecard.yml`) on `main`.

The workflow runs weekly too, because new advisories appear without a change here. A failed weekly run opens an issue labelled `ci-failure` (the `security-report` job, the only one in the workflow with `issues: write`) and the next passing run closes it. See [Scheduled runs](testing.md#scheduled-runs).

## zizmor and online audits

`make check-workflows` runs actionlint and zizmor. `make zizmor` runs zizmor alone (`ZIZMOR_FORMAT=sarif ZIZMOR_OUT=file` writes a SARIF report). zizmor runs its online audits only when `GITHUB_PUBLIC_TOKEN` holds a GitHub token that can read public repositories. Without one it skips them.

## Security tests

The security tests (`tests/wp/security/`, `@group security`) run with the rest of the WordPress suite. To run only them, use `make test-wp ARGS="--group security"`. What they cover is on [Tests and checks](testing.md#security-tests).

## Dynamic security scan

```sh
make dast                        # OWASP ZAP against a throwaway copy of the site (about 45 minutes)
make dast-ms                     # the same in the network admin of a throwaway multisite (about 50 minutes)
```

`make dast` builds an isolated site as its own compose project (`wpun-dast-<token>`, named with the checkout token so each worktree has its own, from `tests/dast/compose.yml`) with the plugin active, an email, a webhook and a Slack channel, the field showcase, two mutes and outdated plugins, scans it with OWASP ZAP and removes it again, volumes included, even when the scan fails. It publishes no ports and shares no container, volume or network with `make up`, so it never touches your local site.

The scan is defined by `tests/dast/zap-plan.yaml`. It logs in as an administrator, spiders and actively scans only the plugin's settings screens, its `admin-post.php` handlers and the Plugins screen itself (for the mute, unmute and skip links and the mute bulk actions; core's own links there are never followed), and then checks that a visitor who is not logged in is turned away from the same URLs. Any Medium or High alert fails the run. The HTML and SARIF reports are written to `security-reports/` (the HTML one is `security-reports/zap-report.html`), and `security-reports/zap-report-full.json` has every alert with the request and response that raised it, so an alert can be checked without a second scan.

It is not run in CI, because the active scan runs every rule to the end: about 40 minutes for the single site and 50 for the network on a 4-core host. Run both before each release (see [Releases](releases.md)).

**Limits.** Security tokens turn away most of the active scan's requests to the POST handlers. That is the plugin working, and why the capability and security token matrix tests remain the real enforcement. The scan looks at the plugin from the outside (reflected input, leaking error pages, headers, redirects); it does not replace them.

**Multisite.** `make dast-ms` runs the same plan on a subdirectory multisite with the plugin network-activated (`tests/dast/compose.multisite.yml`, its own compose project `wpun-dast-ms-<token>`). On a network the settings screen moves to `network/settings.php` and the Plugins screen to `network/plugins.php`; their forms post to the main site's `admin-post.php`, as on a single site (#459). The plan names the two screens with `WPUN_SETTINGS` and `WPUN_PLUGINS`, which the compose files set on the `zap` service, so both runs use one plan. The seed writes the channels and mutes to site options there. Most of what the scan attacks is the same code on both, but the network leg also covers what only a network has: the network admin screens, the network Plugins screen and its bulk actions, and site options. Who may save on a network (`manage_network_options`, and a save only from the main site) is checked by the PHPUnit tests on multisite (`make test-wp-ms`): the capability matrix refuses a site administrator who is not a super admin on every handler, and `test-network-admin.php` refuses a save from another site. `make dast` and `make dast-ms` share a lock and `security-reports/`, so they run one after the other in a checkout.
