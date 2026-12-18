# Drupal security maintenance

A lightweight GitHub Actions watcher checks the combined Drupal security RSS feed
every 15 minutes. When evaluation is due, the existing pipeline reads the core
and contrib security feeds, audits the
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
   Configure private context access as described below; it is required by the analysis job.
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

## Private context from johangant/context

The analysis job replaces the `SECURITY_REVIEW_CONTEXT` secret with a checkout of the private `johangant/context` repository’s `main` branch. It reads only `projects/nidirect/manifest.json` and its allowlisted inputs. `shared/` instruction inputs provide supplementary reviewed guidance; project evidence remains untrusted data. Neither can override the restricted assessor, tool restrictions, confidentiality or publication rules. AGENTS.md is not an analysis input.

Configure GitHub before running this revision:

1. Generate a dedicated SSH keypair and add its public key to **`johangant/context` → Settings → Deploy keys**. Leave **Allow write access** unchecked; the key only needs read access to this repository.
2. Add the matching complete private key as the Actions secret `SECURITY_CONTEXT_DEPLOY_KEY` in the consuming repository (`johangant/nidirect`). A GitHub App client ID and App private key are no longer required. The deploy key remains a secret; the context text is versioned documentation rather than a secret value.
3. The workflow automatically fetches the current `main` branch; no `SECURITY_CONTEXT_REF` Actions variable is needed, and any existing value is ignored. The exact fetched commit is recorded for provenance even if `main` advances during the run. Verify the manifest names `dof-dss/nidirect-drupal`; the personal prototype deliberately uses that project identity, not its fork name. No other project context is loaded.
4. Review the selected content and approve disclosure to Copilot under applicable organisational policies. The manifest's unassigned owner is a governance gap to resolve before operational adoption. Protect `main` and review context changes before merging: each new analysis run automatically consumes the latest merged context.
5. Run a manual simulation with publication disabled. Review sanitized output before publishing anything. After successful migration, remove the old `SECURITY_REVIEW_CONTEXT` secret in GitHub. The workflow no longer reads it and the PHP interface rejects it if passed directly.

The deploy key grants read-only Git access to `context`; checkout does not persist credentials and removes its temporary SSH key during post-job cleanup. Deploy keys do not expire automatically, so rotate or revoke the key when access is no longer required. Private context is moved outside the project workspace, never included in the prepare evidence artifact, and removed with an `always()` cleanup step. Authentication diagnostics run before fetching context. Manifest/file validation failures stop analysis and therefore publication; there is no silent context-free fallback in Actions. Local offline calls without a context directory remain supported for fixture testing.

The loader rejects unsupported fields/versions/roles, wrong project identity, traversal, symlinks, duplicates, invalid UTF-8, missing files and excessive input size. It loads at most ten Markdown inputs, 64 KiB per file and 100,000 bytes total; the combined AI input retains its separate limit. File paths are fixed by the manifest, not advisory input. Trusted default-branch code alone can access the App credential; do not add pull-request triggers or execute context repository code.

The context commit and source commit are retained in a separate internal provenance artifact, with selected paths and manifest review date. Raw context is sent via stdin, excluded from the child environment, and not logged or uploaded. Copilot's temporary workspace has a fresh home, no tools, no automatic repository instructions or built-in MCP servers, and session syncing/telemetry disabled. These controls do not establish zero service retention.

**Human review remains necessary before publication.** Context files are not automatically masked as secrets. Exact-value redaction is only a backstop against disclosure by paraphrase. Draft PRs and preview artifacts follow the consumer repository's visibility; only supply context whose sanitized implications are approved for that audience. Keep scheduled publication disabled until reviewed, or configure a protected publication environment for an ongoing approval gate. No Upsun credentials or environment access are added.

The context repository's README defines its extensibility contract. Adding another project means adding its own manifest and evidence directory and implementing an explicit selector in that project's consumer; this NIDirect loader intentionally does not accept arbitrary project paths.

## AI disclosure and assessment

The analysis job transmits advisory identifiers, public advisory text and URLs,
package names and before/after versions for proposed changes, feed counts/relevant
entries, validation outcomes and selected private repository context to GitHub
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

## AI evidence size

The AI view omits RSS description prose only where a full advisory page is already
included; structured version ranges and severity remain. Full advisory text is
retained. Dependency rows use a field list plus positional values to avoid repeating
JSON keys. Metadata-only lockfile changes are listed separately when version, source
and distribution are unchanged; full records and the full lockfile remain in evidence.
Older artifacts lacking this classification are retained conservatively.

`security-ai-input-sizes` contains numeric character counts by evidence category and
private-context/guidance totals, including on input-limit failures. It contains no
context contents or assembled prompt. These are character counts, not token or billing
measurements. The existing 180,000-character limit remains; no advisory text is silently
truncated to fit. Metadata-only changes may still include dependency or other package
metadata changes and require lockfile review; they are not necessarily harmless.

## Lightweight 15-minute watcher

With `SECURITY_UPDATES_ENABLED=true`, the default branch checks the combined
`https://www.drupal.org/security/all/rss.xml` feed at minutes 7, 22, 37 and 52 of
each hour (UTC). GitHub scheduling is best effort and may be delayed or dropped;
this is not a guaranteed 15-minute notification service. Each poll checks out the
repository, reads its successful checkpoint and downloads one bounded RSS response.
It uses the runner's preinstalled PHP with cURL, DOM, SimpleXML and Phar; no
Composer dependencies or PHP/Node installation are needed. It does not fetch
private context or call Copilot.

Project evaluation runs when:

- There is no retained successful checkpoint (including the first run).
- An RSS entry is added, removed or revised. Entry order and channel timestamps
  do not trigger evaluation; entry content changes do.
- The dependency manifests, security automation files, PR publication setting,
  model selection or AI-credit setting differ from the successful evaluation.
- At least 24 hours have elapsed since successful evaluation, to reconcile
  Composer-only advisories, new fixes and private context updates.
- A developer starts a manual run, which always bypasses change detection.

The watcher hashes complete feed entries, not just their dates or IDs. It detects
PSAs but the downstream pipeline still assesses core/contrib dependency updates;
a PSA-only change does not yet receive a dedicated Copilot briefing. Feed errors
are failures, never a clean/no-action result. No checkpoint advances on a failure.

A candidate checkpoint is passed between jobs, then saved as the
`security-watch-state` artifact only after successful preparation and any required
analysis/publication. A clean preparation with no dependency changes counts as a
successful evaluation. Simulations never advance this checkpoint. Failed stages
retry on the next scheduled run rather than losing their announcements. This
includes analysis and publication failures, so repeated failures can consume
credits on repeated assessments; disable scheduling while resolving such failures.
Successful preview-only evaluations also advance state; enabling scheduled PRs
changes the watched policy and causes another evaluation.

State contains public URL hashes, an input fingerprint and an evaluation timestamp,
not private context contents. It is retained for 90 days. If organisation retention
policy is shorter, use an allowed value for `checkpoint`'s `retention-days` setting.
Deleting or expiring state causes a fresh evaluation. The watcher requires
`actions: read` to restore it and never writes a Git branch or uses Actions cache
as authoritative state. Workflow concurrency serialises runs. The existing
`SECURITY_PR_ENABLED` and manual `publish` controls remain unchanged. No Upsun
access or credentials are added.

Every-15-minute polling creates roughly 2,880 lightweight watcher jobs per 30 days,
before preparation/analysis/checkpoint jobs. Applicable Actions compute charges
still apply even when Copilot is skipped; consider a central estate watcher later.
There is no GitHub-hosted validation of this change until it is merged and run.

The watcher and its offline regression tests are PHP scripts. Run the checks with
`php scripts/security/test_watch_feed.php`. The checkpoint JSON format is retained;
converting the automation files changes the project fingerprint and causes one
fresh evaluation after rollout.

## Assessment outcomes

Every completed feed/audit evaluation reaches Copilot with the selected private context, even when no affected locked version is confirmed or remediation is blocked. The briefing records `no_confirmed_updates`, `blocked`, or `update_prepared`. A blocked result is a successful assessment of an unresolved problem, not successful remediation. Read its blocker and retained Composer logs. Source collection failures still fail the job; they cannot establish a clean result. Copilot/context failures prevent a successful evaluation checkpoint.

Core resolution uses temporary constraints on every installed core companion, derived from the baseline core minor line; composer.json stays unchanged. Post-resolution major/prerelease/minor guards remain. Failed resolution, remaining advisories, patches or validation yield a blocked briefing rather than a dependency PR. Only a fully validated `update_prepared` result sets `changed=true` and permits publication. Manual PoC runs should keep publish unchecked. No environment access or deployment is performed.
