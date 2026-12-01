# Daily Drupal security maintenance

This GitHub Actions workflow reads both Drupal security RSS feeds, audits the
complete Composer lockfile (including development and third-party PHP packages),
attempts a targeted update, and prepares a GitHub Copilot-assisted draft PR description.
It complements the existing CircleCI pipeline and never merges or deploys.

The maintenance scripts and offline test runner use PHP 8.3, with cURL, DOM,
SimpleXML, libxml and mbstring extensions. Version matching uses Composer's own
bundled Semver library. No Python runtime or additional project packages are needed.
The separate analysis job installs a pinned Copilot CLI into runner temporary
storage using Node.js 22. It runs a custom assessor with `tools: []`; PHP handles
all dependency commands, output formatting and publication preparation.

## First run

1. Review these files and merge them into the repository's default branch using
   your normal process. No automation is activated merely by adding these files:
   scheduled runs are gated by `SECURITY_UPDATES_ENABLED`.
2. Configure Copilot authentication. The current remote is a personal repository:
   add the Actions secret `COPILOT_GITHUB_TOKEN`, containing a **fine-grained PAT**
   created under the Copilot-licensed user's personal account with the account
   permission **Copilot Requests: read**. Classic PATs are not supported. Keep
   repository access as narrow as possible; this token never publishes the PR.
   The user's Copilot plan and organization policies must permit CLI use.
   For an organization-owned repository, the built-in `GITHUB_TOKEN` can instead
   be used when the organization enables **Copilot CLI** and **Allow use of
   Copilot CLI billed to the organization**. The analysis job alone grants
   `copilot-requests: write`. A personal repository's Actions token does not
   automatically gain access through a team Copilot seat. No OpenAI API key or
   personal Codex subscription is used.
3. Optionally set `COPILOT_SECURITY_MODEL` to an enabled Copilot CLI model;
   otherwise Copilot chooses its default. `COPILOT_MAX_AI_CREDITS` defaults to
   `20` (positive integer, maximum `1000`). This is a **soft** per-response limit,
   not a hard spending guarantee. The CLI has a 240-second process timeout and
   the analysis job a 10-minute timeout, without retries or autopilot. The JSON
   evidence/context bundle is capped at 180,000 characters and the PR body at
   60,000 characters. Copilot/Actions usage follows the configured account's
   billing; do not assume a team seat provides unlimited automation usage.
   Optionally add `SECURITY_REVIEW_CONTEXT` as described below.
4. If dependency installation needs private repository access, add
   `SECURITY_COMPOSER_AUTH` containing a Composer authentication JSON object with
   read-only credentials limited to the required package repositories. Prefer
   HTTPS credentials; SSH-only dependencies require a separately reviewed setup.
   No credentials are read from this project's local machine.
5. Run **Actions → Drupal security updates → Run workflow** on the default branch
   with **publish** unchecked. This still downloads dependencies and calls the
   Copilot service when an update succeeds, but does not write a branch or PR.
6. Review the `security-evidence` artifact and, when successful, `security-pr`
   artifact containing the proposed lockfile and PR body. Artifacts expire after
   14 days. Composer logs are redacted for configured authentication values and
   URL userinfo; treat artifacts as internal project data nonetheless.
7. Enable **Allow GitHub Actions to create and approve pull requests** in the
   repository's Actions workflow permissions if using `GITHUB_TOKEN` for PRs.
   This workflow creates PRs; it never approves them. Ensure branch protection
   requires human review and the expected CI checks.
8. Run manually with **publish** checked to create a draft PR. After review, set
   `SECURITY_UPDATES_ENABLED=true` for daily scans at 07:23 UTC. Set
   `SECURITY_PR_ENABLED=true` separately to allow scheduled PR publication.
   Daily scans without publication still run analysis and incur Copilot usage when
   they produce an update. GitHub schedules are best effort and can be delayed;
   they are not an emergency security alerting service.

No GitHub settings, secrets, schedules, branches or PRs are configured by the
local draft itself. The workflow must be reviewed and enabled in GitHub.

## PR credentials and CI

The default `GITHUB_TOKEN` has write permissions only in the publication job.
GitHub generally does not trigger additional GitHub Actions workflows for events
created by that token. To trigger normal PR Actions checks, configure the optional
`SECURITY_PR_TOKEN` secret using a fine-grained PAT with **Contents: read/write**
and **Pull requests: read/write**, limited to this repository. A GitHub App token
can replace it if the team prefers short-lived credentials; generating that token
would require an additional workflow step.

Confirm how the repository's CircleCI integration handles automation-authored
draft PRs. The workflow does not assume CircleCI ran and does not claim that
application tests passed. Do not make this PR ready for merge until the required
checks have run. Only use `automation/drupal-security` for this workflow: its PR
branch and description are regenerated, so manual edits there may be replaced.
Do not edit this automation branch by hand. Base advancement during a run blocks
publication; rerun against the new default-branch commit.

## Scope and failure behavior

- Both RSS feeds are required. Feed entries are deduplicated and matched to
  installed Drupal project names. Named Drupal affected-version fields are
  evaluated using Composer's bundled Semver library, independently of audit.
  Confirmed RSS vulnerabilities trigger updates even when audit indexing lags.
  The audit additionally checks the full lockfile and third-party PHP packages;
  relevant full Drupal advisory pages provide assessment context.
- RSS project matches without affected-version fields and not confirmed by audit
  are listed in the run summary as warnings, even when audit has no findings.
  Their applicability requires manual review. They are also listed on an update
  PR; the workflow does not invent version ranges or speculative fixes. An invalid
  published constraint stops the run rather than being treated as unaffected.
  Advisories without an unambiguous project identity are also flagged for manual
  review; links to related modules are not treated as affected project identities.
- The full lockfile is re-audited every day, so unresolved findings are revisited
  even after an advisory has aged out of RSS. Unsupported/development releases,
  non-Composer code and actual runtime exposure need separate review. The audit
  evidence retains abandoned-package information; abandonment alone does not
  produce a dependency update.
- All packages with known advisories are targeted in one consolidated PR. Core
  updates coordinate the core packages already required by this project.
  `--with-all-dependencies --minimal-changes` allows necessary related changes.
- Composer constraints, patches and security blocking are preserved. No manifest
  edits, major version transitions, stable-to-prerelease changes, core minor
  upgrades, ignored platform requirements or reference-only refreshes are allowed.
  Existing dev/legacy version formats may therefore require manual intervention.
- Preparation runs PHP 8.3 and Composer 2.9. Resolution disables plugins/scripts;
  the subsequent full installation enables the existing approved project plugins
  so patch failures are caught. Verify the PHP/Composer versions as project CI
  evolves. Dependency code and plugins run without a Copilot token, confidential
  review context or PR write token.
- Composer validation, full installation, platform checks, repeated RSS version
  matching and a post-update audit
  must pass. Tracked changes beyond `composer.lock`, including scaffold changes,
  stop publication for manual review. Only the resulting lockfile is published.
- Feed, dependency, patch, Copilot or validation failures stop the run. They do not
  create a purportedly successful remediation PR. The Actions summary and retained
  evidence show the blocker. Configure normal GitHub Actions failure notifications;
  this draft does not send messages, create incident issues or page responders.
- A single owned branch prevents duplicate PRs. It is rebuilt from the default
  branch, so unmerged updates are reconsidered daily. A merged/closed PR can be
  followed by a new PR when a later run produces changes. Stale PRs are not
  automatically closed when no vulnerable dependencies remain on the base branch.

## Confidential context through Actions secrets

`SECURITY_REVIEW_CONTEXT` is an optional Actions secret, available only to the
PHP analysis step. Use it for approved, non-credential deployment context such
as which features are enabled, broad exposure assumptions, compensating controls,
and questions the reviewer should consider. Plain text or JSON is accepted.
Never put passwords, private keys, API tokens, production records or explicitly
sensitive classified material into this context. Scope repository or organization
secrets to the intended repository and follow your team's data-handling policy.

The raw context is sent to GitHub Copilot for inference. It is not printed,
written to the evidence files, copied into the child environment, or uploaded as
an artifact. Copilot runs from a unique temporary workspace with a fresh
`COPILOT_HOME`, no repository instructions, no built-in MCP servers and a
`tools: []` custom agent. The prompt goes over stdin; `@` characters are JSON
escaped to prevent automatic file attachment expansion. Session syncing and
client telemetry are disabled, and local temporary CLI data is removed afterward.
Those controls do not imply zero retention by GitHub or the configured model
provider: apply the organization's Copilot policies and terms.

You have opted to allow a **sanitized context-informed assessment** in the PR.
Copilot is instructed to express only general risk implications, label them as
inferences, and omit private configuration facts and identifiers. PHP additionally
redacts exact context text, substantial individual lines and JSON string values.
This is a backstop: GitHub secret masking and exact-value redaction cannot detect
every paraphrase or inference that reveals confidential information.

**Preview and review the generated assessment before publication.** A draft PR
in a public repository is public too. The preview `security-pr` artifact contains
the generated assessment, so its visibility follows repository/Actions access;
it is not a confidential-report store. Supply only context whose sanitized
implications are approved for that audience. Keep `SECURITY_PR_ENABLED` off until
the context and output have been reviewed. For a continuing human publication
gate, configure a protected GitHub environment with required reviewers and attach
it to the publish job; this draft does not provision or enforce such a gate.

## AI disclosure and assessment

The analysis job transmits advisory identifiers, public advisory text and URLs,
package names and before/after versions for proposed changes, feed counts/relevant
entries, validation outcomes and optional `SECURITY_REVIEW_CONTEXT` to GitHub
Copilot. It does not automatically send repository source/configuration, command
logs, credentials, a database dump or the full lockfile. Package changes reveal
some dependency inventory. Approve that disclosure and any optional context
before enabling the workflow.

Copilot has no tools or write authority. Its output cannot select commands or
modify the published lockfile. Advisory/context prose is untrusted input;
generated text is marked as Copilot-written, HTML-escaped and notification
mentions are defanged. Published severity is distinguished from site exposure;
unsupported exposure conclusions remain unknown. A human must verify the
assessment, Drupal update hooks and deployment/rollback implications.

## Local checks (offline)

```sh
php scripts/security/test_drupal_security.php
php -l scripts/security/drupal_security.php
php -l scripts/security/match_ranges.php
php -l scripts/security/test_drupal_security.php
git diff --check
```

`prepare` performs network access and dependency installation; `analyse` transmits
the described bundle and incurs Copilot usage. They are intentionally not included
in the offline checks. Actions are pinned to immutable commits; review and update
those pins as part of routine maintenance.

References:

- <https://www.drupal.org/security/rss.xml>
- <https://www.drupal.org/security/contrib/rss.xml>
- <https://getcomposer.org/doc/03-cli.md>
- <https://docs.github.com/en/copilot/how-tos/copilot-cli/use-copilot-cli-in-actions>
- <https://docs.github.com/en/copilot/how-tos/copilot-cli/set-up-copilot-cli/authenticate-copilot-cli>
- <https://docs.github.com/en/copilot/reference/copilot-cli-reference/cli-programmatic-reference>
- <https://docs.github.com/en/copilot/reference/custom-agents-configuration>
- <https://docs.github.com/en/actions/how-tos/writing-workflows/choosing-when-your-workflow-runs/triggering-a-workflow>
- <https://github.com/peter-evans/create-pull-request>

## Simulate core and contrib versions together

In Actions → Drupal security updates → Run workflow on the default branch,
set `test_package_versions` to a JSON object, for example:

```json
{"drupal/core":"11.4.13","drupal/webform":"6.3.0"}
```

This illustrates the input format, not a claim that Webform 6.3.0 is affected by
an advisory. Choose versions against the actual advisory and current lockfile.
Leave publish unchecked. Any nonempty simulation input disables publication,
even if publish is checked. The legacy `test_core_version` input still works;
conflicting core values are rejected.

For local use in a disposable checkout:

```sh
SECURITY_TEST_PACKAGE_VERSIONS='{"drupal/core":"11.4.13","drupal/webform":"6.3.0"}' \
  php scripts/security/drupal_security.php prepare --output /tmp/security-evidence
```

Only installed drupal/package names and exact stable x.y.z versions older than
the locked version are accepted (up to 20 packages). Core stays on its current
minor line and required core companion packages are aligned automatically.
Core companions cannot be selected separately. Root constraints are preserved;
Composer also checks transitive compatibility. No manifest edits are made.
Prerelease and legacy non-semantic versions require a separately reviewed test.

The baseline command alone disables security blocking and does not install or
execute package code. Remediation uses normal security blocking and full install
checks. Evidence includes original-composer.lock, simulated-composer.lock and
simulation.json recording requested original/simulated versions. Compare the
proposed lockfile against simulated-composer.lock; review all related changes.
Feeds and audits remain live: an older package need not have a known advisory.
A clean baseline yields no AI assessment; blocked resolution or installation
stops analysis. This input does not fabricate advisories or assert expected IDs.

## Reading the run summaries

Prepare shows the outcome and a compact validation status. Simulation baselines,
full package changes and individual checks are expandable; command logs remain in
`security-evidence`. Applicability warnings remain visible.

Analyse includes the proposed PR body. Its QA guidance focuses on advisory-specific
behaviour and expected outcomes, including Solr/search, Drupal caching and connected
services such as Fastly. These are impact questions, not assumptions that the services
are enabled or affected. Unknown configuration must remain explicit.

Upsun deploy hooks already run the required Drush commands. Review their success
rather than repeat those commands manually. For local preparation after installing
the proposed dependencies, use `ddev drush deploy -y` with the correct site URI where
needed. This covers the standard Drush deployment sequence, not custom hosted hooks,
search reindexing, CDN invalidation or application QA. Do not prescribe those extra
operations without evidence that the update requires them.
