# Threat model: Drupal Helpers
<!-- threat-model-format: 1 -->

## System
Drupal Helpers is a Drupal module that ships helper services and a static `Helper` facade for deploy and update hooks.
Site developers call it from their own modules' deploy, post-update and update hooks, run through `drush deploy` or `update.php`.
It adds no routes, forms, permissions or plugins, so site visitors and editors never reach it directly.
The GitHub repository mirrors the code to Drupal.org through `.github/workflows/deploy.yml`.
`tests/`, `scripts/` (including the `scripts/docs.php` README generator), `.github/` and the agent files don't ship: `.gitattributes` export-ignores them.
`logo.png` and the social preview card in `.github/assets/` don't ship for the same reason.

## Principals
- P1 Content in the database: term names, menu link titles, aliases and redirects that editors created before a deploy (assumed). Controls: values that helpers read back, such as in tree export and sync. Trusted for: nothing.
- P2 Site developer: writes the deploy hooks that call the helpers, and supplies the CSV files and config YAML they import. Controls: every argument of the public API. Trusted for: anything a deploy hook can already do.
- P3 Repository collaborator with write access: pushes branches and opens pull requests on GitHub. Controls: commit content, branch names. Trusted for: changes that pass review on a protected branch.
- P4 Maintainer (maintain or admin role): creates version tags, approves the `release` environment and manages repository settings. Trusted for: releases.

## Assets
- A1 Drupal.org deploy SSH key (`DEPLOY_SSH_KEY`): push access to the Drupal.org project repository, so to every site that installs a release.
- A2 Site integrity during a deploy: helpers create, update and delete config, entities, fields, roles, permissions and modules.
- A3 Messages and logs that a deploy prints in Drush, `update.php` and the `drupal_helpers` logger channel.

## Wanted
- W1 A path where a branch, tag or pull request a P3 controls runs code in a job that holds A1, or publishes to Drupal.org without P4. Where: S4. Why: A1 reaches every installing site. (assumed)
- W2 A value from P1 or a CSV file that reaches a message or log unescaped. Where: S1, S2. Why: `update.php` renders messages in a browser. (assumed)
- W3 A helper that deletes or overwrites more than its arguments name, such as a sync mode that removes unrelated terms or links. Where: S1. Why: deploys run unattended on production. (assumed)
- W4 A permission or role helper that grants something its caller didn't name. Where: S1. Why: privilege on the deployed site. (assumed)

## Not wanted

## Validation
- V1 A finding names the principal, the input it controls and the path from the entry point to the sink, with file and symbol for each step.
- V2 A finding against S1-S3 assumes P2 is trusted: it shows input from P1 or a file a P2 didn't author reaching the sink.
- V3 Check helper behavior with `ahoy test-unit` and `ahoy test-kernel`. Check a workflow finding against the rulesets and environments in the repository settings, which the source doesn't show.

## Surfaces
### S1 Helper public API
- paths: `src/Helper.php`, `src/Helpers/**`, `src/Report/**`, `src/Traits/BatchTrait.php`, `src/Traits/TreeSyncTrait.php`, `src/Traits/TreeExportTrait.php`, `src/Traits/PathUriTrait.php`, `drupal_helpers.services.yml`
- reached by: P2, with data from P1
- input: method arguments from deploy hooks; existing entity values read back during sync and export
- invariants:
  - I1 Each report message passes every variable value through a `t()` placeholder, and the reporter logs it as a `@message` placeholder value. The reporter removes the terminal control characters from each message, except tabs and newlines. Enforced: `src/Report/Reporter.php` `surface()` and `stripControlCharacters()`.
  - I2 Granting a permission that no module defines throws before the role changes. A missing role is skipped with a warning, and nothing is granted or revoked. Enforced: `src/Helpers/Role.php` `assertPermissionsExist()`, `grantPermissions()` and `revokePermissions()`.
  - I3 The facade throws before returning a helper whose required modules aren't installed. Every `HelperBase` helper that needs a module declares it. Enforced: `src/Helper.php` `checkModules()`, called with each helper's `requiredModules()` and with `locale` for `translation()`.
  - I15 `Entity::deleteAll('user')` keeps the anonymous account (uid 0) and the administrator account (uid 1). Core deletes the content of each deleted account with it, so a warning reports the number of nodes and comments first. Enforced: `src/Helpers/Entity.php` `deleteAll()` and `reportAccountContent()`.
  - I16 `User::create()` returns an existing account only when both its username and its email match, and throws when another account shares only 1 of them. Enforced: `src/Helpers/User.php` `create()`.
  - I17 Each batched call in a hook keeps its own state in the sandbox, matched by its position among the hook's batched calls, so 1 call never processes another call's items. This relies on the runner unsetting `#finished` after each invocation, as core and Drush do, and on the hook making its batched calls in the same order each time. Enforced: `src/Traits/BatchTrait.php` `batch()`.
  - I19 Each `Field` method takes the entity type first and throws when it is not defined, and `delete()` removes the storage of that 1 entity type only, so a call with its arguments out of order never deletes another storage. Enforced: `src/Helpers/Field.php` `assertEntityType()` and `delete()`.
  - I24 `User::assignRoles()` and `removeRoles()` match an identifier that contains `@` against the email only. They match any other identifier against the username only. Both matches ignore the case only, whatever the database collation treats as equal. So a P1 account whose username is the target email gets no role. An email that more than 1 account shares throws. Enforced: `src/Helpers/User.php` `findUser()`.
  - I27 `User::create()` and `createMultiple()` throw when `$fields` holds a `roles` key, before they look up or create an account. The named roles of a new account come only from `$roles`. Enforced: `src/Helpers/User.php` `assertNoRolesField()`.
  - I28 `Redirect::create()` and `createMultiple()` throw when a status code or a target fails the checks of I18 and I25, before they look up or create a redirect. `createMultiple()` checks every item before it creates the first redirect. Enforced: `src/Helpers/Redirect.php` `assertRedirect()`.
- sinks: entity save and delete, role permission changes, module install and uninstall, messenger and logger output

### S2 CSV import and export
- paths: `src/Traits/CsvTrait.php`, `src/Traits/CsvBatchTrait.php`, `src/Helpers/Redirect.php`, `src/Helpers/Alias.php`
- reached by: P2, with file content from wherever P2 got it
- input: CSV rows of sources, targets, status codes, system paths, aliases and languages; export file paths
- invariants:
  - I4 An unreadable or missing CSV file throws before any row is processed. Enforced: `src/Traits/CsvTrait.php` `readCsvRows()`.
  - I5 Row values reach report messages only through `t()` placeholders. Enforced: `src/Traits/CsvBatchTrait.php` `batchCsv()`, and each `$this->t()` call in `src/Helpers/Redirect.php` and `src/Helpers/Alias.php`.
  - I18 A CSV redirect row saves only with status code 301, 302, 303, 307 or 308. Enforced: `src/Helpers/Redirect.php` `parseStatusCode()`, called from `validateImportRow()`.
  - I25 A CSV redirect row saves only when its target builds into a URL. A `javascript:` or `data:` target, or a route that doesn't exist, fails the row. Enforced: `src/Helpers/Redirect.php` `targetUri()`, called from `upsert()`.
  - I26 A CSV export prefixes `'` to each part of a cell, between semicolons and line breaks, whose first character after leading spaces and newlines is `=`, `+`, `-`, `@`, a tab, a carriage return or `'`, so a P1 value reaches a spreadsheet as text. The export doubles each quote and gives a backslash no special meaning. A CSV import removes that prefix from every column, lookup keys included, so a hand-written source `'=sale` matches the redirect `=sale`. Enforced: `src/Traits/CsvBatchTrait.php` `escapeCsvCell()` and `unescapeCsvCell()`.
- sinks: redirect and path alias entity saves and deletes, the export file writes to a path P2 names
  - `Redirect::deleteFromCsv()` and `Alias::deleteFromCsv()` match by path and language. An empty language column matches `und` only. A redirect source with a query matches that query only, and a source without one matches every query.
  - `Alias::importFromCsv()` renames the existing alias of each path and language the CSV names. It fails a row whose alias another path already uses.
  - An invalid row throws `InvalidArgumentException`, which `batchCsv()` catches, so the row counts as failed and the rest of the file still runs.

### S3 Config and module operations
- paths: `src/Helpers/Config.php`, `src/Helpers/Module.php`
- reached by: P2
- input: module and config names; YAML files under a module's `config/<subdirectory>/`
- invariants:
  - I6 `import()` reads YAML only from the named module's own `config/` directory. It throws before reading when the config name or the subdirectory isn't a single path segment, and it throws on a missing file without saving. Enforced: `src/Helpers/Config.php` `import()`.
- sinks: config writes and deletes, module uninstall, the forced removal of an orphaned module's entities and config

### S4 CI and release pipeline
- paths: `.github/workflows/**`, `.github/release-drafter.yml`, `scripts/eddy-tooling`, `scripts/.eddy-tooling-version`, `renovate.json`
- reached by: P3, P4, and upstream action and package publishers
- input: branch and tag names, commit content, action and tooling releases
- invariants:
  - I7 Every workflow starts from `permissions: {}` and grants each job only what it needs. Enforced: `.github/workflows/*.yml` `permissions`.
  - I8 Deploy runs only for a successful `Test` run of a push to this repository. Enforced: `.github/workflows/deploy.yml` job `if`.
  - I9 Only a version tag on the default branch or a `[0-9]+.x` branch deploys as a tag. Enforced: `vendor/bin/eddy-deploy` of `drevops/eddy-tooling` 1.6 or newer, which `.github/workflows/deploy.yml` step `Deploy to Remote` runs. The deployed commit selects the tooling release, and the step `Check that the tooling supports the deployment rules` stops the job on an older one.
  - I10 A version tag deploys through the `release` environment, which needs a P4 review. The default branch and the `.x` branches deploy through `canary`, which has none. A `workflow_run` job's ref is always the default branch, so the environment's branch policy doesn't apply, and the `environment` expression in `deploy.yml` holds this invariant alone. The expression sends a tag that ends in `.x` and holds no `-`, such as `9.x`, to `canary`, and I9 stops that tag. Enforced: `.github/workflows/deploy.yml` `environment`.
  - I11 `scripts/eddy-tooling` installs the tooling release that `scripts/.eddy-tooling-version` allows. When the file is missing, it installs the newest release and records it. Enforced: `scripts/eddy-tooling`.
  - I12 The `audit-repository` job holds `id-token: write` and `security-events: write`, skips pull requests, and pushes and manual runs on a ref other than the default branch, and runs only SHA-pinned actions, so it executes no repository code. Enforced: `.github/workflows/audit.yml` job `audit-repository`.
  - I13 The `audit-code` job runs on pull requests with `security-events: write` and executes no repository code: CodeQL uses `build-mode: none` and Semgrep runs in a digest-pinned image. A fork pull request gets a read-only token. Enforced: `.github/workflows/audit.yml` job `audit-code`.
  - I14 The `lint` job restores and saves the npm cache for CSpell only on push events, so a pull request can't seed a cache that a later run restores. Enforced: `.github/workflows/test.yml` step `Setup Node.js` `cache`.
  - I20 Renovate never merges action updates automatically in `assign-author.yml`, `deploy.yml` or `draft-release-notes.yml`, or for `scorecard-action`, and proposes no major updates. Enforced: `renovate.json` `packageRules`.
  - I21 `Assign author` skips pull requests opened by `renovate[bot]`, so a new digest of its action that no one reviewed never runs with `pull-requests: write`. Enforced: `.github/workflows/assign-author.yml` job `if`.
  - I22 The default branch and the branch that `DEPLOY_BRANCH` names fail to deploy when both exist, so neither overwrites the other's destination. A P3 who pushes a branch with that name can block default-branch deploys until the branch is deleted. Enforced: `vendor/bin/eddy-deploy` of `drevops/eddy-tooling` 1.6 or newer, which `.github/workflows/deploy.yml` step `Deploy to Remote` runs. The deployed commit selects the tooling release, and the step `Check that the tooling supports the deployment rules` stops the job on an older one.
  - I23 `scripts/eddy-tooling` stops before Composer runs when `composer.dev.json` declares a remote tooling patch without a 64-hex `sha256` key. A `file://` patch counts as local. Enforced: `scripts/eddy-tooling` `unpinned_patches()`.
- notes: Renovate's custom regex manager updates the digest-pinned Semgrep image in `audit.yml` and merges it automatically, and docker updates have a timestamp-optional release-age gate. The image runs in `audit-code` with no token and `persist-credentials: false`, so a compromised image can only change the SARIF upload.
- sinks: `DEPLOY_SSH_KEY` on the runner, `git push` to Drupal.org, Renovate automerge of action and Semgrep image updates, code scanning uploads

## Global invariants
- G1 The module exposes nothing to site visitors: it registers no routes, forms, permissions or plugins. Enforced: the absence of `*.routing.yml`, `*.permissions.yml` and `src/Form/`.
- G2 Every `[0-9]+.x` branch can publish a version tag through I9, so each one needs the same protection as the default branch (assumed).
