# CLAUDE.md

Project conventions for Claude (Anthropic CLI / agent sessions) working on this repository. Sessions inherit nothing across cold starts, so the durable rules live here. The workflow mirrors `rpgmem/ffcertificate`'s; where this file is silent, that repository's `CLAUDE.md` is the reference.

**Where a section lives.** This file loads in every session. A section that only work on certain files needs can move to `.claude/rules/<topic>.md` with a `paths:` list: Claude Code loads that file when a session reads or edits a matching file, and this file keeps a short pointer that names it. A rule that must be known before code is written anywhere — a prohibition, a rule a push can break, a convention across the code — stays here. A rule file without `paths:` loads in every session like this one, so its text belongs here instead.

## Language

Every versioned artifact is in **English**: code, comments, docblocks, i18n source strings (translations live in `languages/`), `CHANGELOG.md`, commit messages, issue and PR titles and bodies. The conversation with the maintainer is in Brazilian Portuguese, and that does not decide the language of anything committed — a PR body is composed in the flow of the conversation, so the discipline belongs at the moment of writing it.

## Branches and pull requests

- **`main`** is production. It changes only through the release PR (`develop → main`) and through `hotfix/*` PRs.
- **`develop`** is the integration branch and the default base for every feature PR.
- Feature branches are `claude/<short-kebab-description>`, cut from `develop`. Always go through a PR, so the commit goes through CI.
- Open PRs as **draft**, flip to ready, then enable **auto-merge (SQUASH)**. When a PR completes a pre-agreed unit, flip it straight to ready. When its scope emerged mid-session, confirm with the maintainer first.
- When `develop` moves under a PR, the PR is `behind`. Update the branch; don't wait it out.
- `Closes #NNN` does not auto-close an issue when the PR merges into `develop`, because the default branch is `main`. Close the issue by hand when the work lands, and tick its checkboxes or map each one to the PR that shipped it.
- An agent's credential can create and update refs but **cannot delete a ref** (HTTP 403). Deleting a branch that survives the merge is the maintainer's job (see "Issues, pull requests and the merge queue").
- Dependabot targets `develop`. A security update opens against `main`: retarget it to `develop`.
- `dependabot-automerge.yml` arms squash auto-merge on Dependabot's patch and minor updates, the same as Free Form Certificate; the required checks still gate the merge. Majors stay manual, because a major can change behaviour the checks do not see. A merge made with the workflow's token does not trigger other workflows, so `deploy-develop.yml` skips it, which only matters for testes and only until the next merge.

## Issues, pull requests and the merge queue

The same standard as Free Form Certificate (its `CLAUDE.md` → "Issues, pull requests and the merge queue"). The layout lives in the templates — `.github/ISSUE_TEMPLATE/` (bug, feature, task) and `.github/PULL_REQUEST_TEMPLATE.md` (plus `PULL_REQUEST_TEMPLATE/release.md`, reached with `?template=release.md`); the rules around them are here.

- **An issue before the PR.** Every PR names the issue it closes. Exempt, and only these: a trivial docs or chore change, a Dependabot PR, the `release: X.Y.Z` bump and the CHANGELOG SHA backfill. An agent opens the issue itself, in English, from the task template.
- **Titles.** Issue: `Area: the problem in one sentence`. PR: `type(scope): summary`, `type` one of `feat`, `fix`, `docs`, `test`, `refactor`, `chore` — it becomes the squash subject on `develop`. Release titles keep their own shape.
- **Labels: one type, one area.** Type is `bug`, `enhancement`, `task`, `documentation` or `security`; area is an `area:` label — `area:queue`, `area:smtp`, `area:cron`, `area:admin` or `area:infra`. `duplicate`, `invalid` and `wontfix` say why something closed unmerged, and `dependencies` and the ecosystem labels belong to Dependabot, whose config applies them. An agent cannot create a label, only apply one that exists.
- **A PR carries the labels of the issue it closes.** The agent's tool opens a PR with no labels and cannot set them at creation, so the agent applies them as the next step, before marking it ready. Every issue and every PR carries its type and its area; a PR that only names its issue in the body is unlabelled until someone labels it, which is how the alignment PRs of 2026-10-12 went out bare in three repositories.
- **One merge at a time.** Only one PR is ready with auto-merge armed; the others wait as drafts. After a merge the next PR takes `develop` by a merge, never a rebase; `CHANGELOG.md` conflicts keep both bullets, translation catalogues are recompiled rather than hand-edited, the touched tests run again, and only then is it flipped to ready and armed.
- **After each merge** the agent closes the issue by hand, ticking or naming each acceptance criterion.
- **Branches.** Settings → General → "Automatically delete head branches" is on, so GitHub deletes a merged PR's branch. Whatever survives, the agent lists at the end of the batch for the maintainer to delete; local worktrees the agent removes itself.

## Agent tooling — `.claude/skills/` and `.claude/agents/`

Adapted from Free Form Certificate (#273). The `ship` skill runs the steps of "Issues, pull requests and the merge queue" in order, from the issue to the close-out; the `steward` skill holds this repository's conventions for CI failures, conflicts and the merge queue, and is read on every PR event; the `i18n-string` skill covers a translatable string end to end. One agent, `pre-push-check` (Sonnet), runs the checks a diff needs and returns only the failures, so long test output stays out of the conversation. The repository is small enough that a search or a repeated edit is cheaper inline than delegated, so Free Form Certificate's `code-search` and `mechanical-edit` agents are not ported; add them if that stops being true. `ClaudeToolingTest` holds every skill and agent to a `name` matching its file, a `description`, an accepted `model`, and a mention here.

## Versioning and CHANGELOG

- The version lives in three places, all updated in the same commit:
  - the `Version:` header in `total-mail-queue.php`;
  - `Plugin::VERSION` in `src/plugin.php`;
  - `Stable tag` in `readme.txt`.
- The PHP floor lives in four places, also kept in step:
  - the `Requires PHP:` header;
  - `readme.txt`;
  - `Plugin::REQUIRES_PHP`;
  - the PHPCompatibility `testVersion` in `phpcs.xml.dist`.

  `composer.json` declares the same floor.
- Feature PRs never bump the version. Their CHANGELOG entry goes under `## [Unreleased]`, grouped by `Added` / `Changed` / `Fixed` / `Removed` / `Security` / `Deprecated` and no other heading (tests, refactors, schema and hooks fold into these). Append the bullet at the end of its heading.
- **The CHANGELOG follows Free Form Certificate's format.** A bullet is a bold lead sentence, the PR or issue reference, then one or two short sentences — aim for 300 characters; the PR holds the detail. No version-bump bullets, no blockquote intros, no `---` between versions, no link-reference list. A released heading reads `` ## [X.Y.Z] (YYYY-MM-DD) — `<short-sha>` ``, the sha being the release commit on `main`.
- **The release PR condenses `[Unreleased]` when it needs it, by story and not by PR.** `release.yml` publishes that section verbatim as the GitHub Release notes, so it is what a reader of the release sees.
  - **When to condense.** Two cheap signals say a condense is due:
    - the median bullet is well above the 300-character target;
    - the same heading appears twice, which shows that batches were appended without anyone re-reading the section.
  - **Check that nothing was lost.** After condensing, verify programmatically that every issue that delivered work is still cited. A reference may leave only when it was a precedent quoted in prose.
  - **A large delivery gets its own `####` heading** under `Added`. Its bullets do not restate the context the heading already gives.
  - **A fix to something no release has shipped belongs to its delivery,** not to `Fixed`. Its reference joins the delivery's bullet. `Fixed` holds only fixes to what a release shipped, and ⚠ marks only what breaks something a release shipped.
  - **A published section is a record.** Its Release body cannot be edited by an agent, so an older version's section changes only to correct a fact, never to be condensed.

  The rule comes from Free Form Certificate (#2989), where condensing the 7.0.0 section took 121 bullets down to 27.

## Releases

1. On `develop`, through a dedicated `release: X.Y.Z` PR:
   - bump the three version sites;
   - condense `[Unreleased]` by story if it needs it ("Versioning and CHANGELOG" above);
   - rename `[Unreleased]` to `## [X.Y.Z] (YYYY-MM-DD)` (the sha comes at step 5);
   - add a fresh `[Unreleased]` above it;
   - read `git diff origin/main...origin/develop -- readme.txt languages/readme-pt_BR.txt`: a change on one side only is a translation left behind (see "Translations").
2. Open the `develop → main` PR. Keep it draft until the maintainer confirms the production release.
3. After the squash lands on `main`, tag that commit (`vX.Y.Z`) and push the tag. `.github/workflows/release.yml` then:
   - checks the tag against the header version;
   - builds `total-mail-queue-X.Y.Z.zip`, staged through `.distignore`;
   - publishes a GitHub Release whose notes are that CHANGELOG section, marked as the latest.

   The build is `bin/build-release-zip.sh`, which the Lint workflow also runs against the newest tag on every PR, so a broken `.distignore` or CHANGELOG section fails there rather than at the release.

   **Pushing the tag publishes a production release, so an agent hands that command to the maintainer and does not run it.** Verify `HEAD` equals `origin/main` before tagging.
4. Reset `develop` to `main` (`git reset --hard origin/main`, then a force-with-lease push). Don't rebase: the squash already contains every develop commit.
5. Through a normal PR to `develop`, append `` — `<short-sha>` `` to the new heading, with the width `git rev-parse --short` gives for the squash commit. It must come after step 4, which would discard it, so the tagged tree never carries its own sha and the newest heading on `main` lacks one until the next release.

**Every released version has a `vX.Y.Z` tag** on the commit whose `Version:` header declares it, and the CHANGELOG heading names that commit. The history before 2.10.0 was tagged after the fact, each tag on the commit the CHANGELOG names for that version: the one that carries what the section lists and nothing from the next. Their releases are published by hand, from Actions → Release → Run workflow with the tag: the run packages the tag's files with the current `.distignore` and notes from the current CHANGELOG, and never marks the release as the latest, because the plugin's updater reads `releases/latest`. The same run rebuilds a release whose CHANGELOG section was corrected later; the published body otherwise keeps the text it was released with. The entries below 1.5.0 belong to the original plugin, [Mail Queue](https://wordpress.org/plugins/mail-queue/) by WDM; the CHANGELOG says so above them, and they have no tags here.

The zip ships no Composer or npm dependency. The autoloader is inline in `total-mail-queue.php` and `lib/` is vendored. Anything new at the repository root that should not ship goes into `.distignore`.

## Deploy to testes

`.github/workflows/deploy-develop.yml` runs on every push to `develop` (and by hand through `workflow_dispatch`). It rsyncs the tree to the testes site, the same host Free Form Certificate deploys to, and then runs a smoke check there.
- **What lands is what a release would ship.** The rsync excludes `.distignore`, the list `release.yml` builds the zip from, and `--delete` keeps the directory an exact copy.
- **Secrets**, set in this repository: `TESTES_SSH_HOST`, `TESTES_SSH_USER`, `TESTES_SSH_KEY` (no passphrase) and the optional `TESTES_SSH_PORT` carry the same values as in `rpgmem/ffcertificate`. `TESTES_REMOTE_PATH` is this plugin's own folder: `…/wp-content/plugins/total-mail-queue`, absolute, no trailing slash.
- **The path is checked before anything is sent.** `--delete` empties whatever directory it is pointed at, so the workflow refuses a `TESTES_REMOTE_PATH` that is not absolute or does not end in `/wp-content/plugins/total-mail-queue`. The first deploy ran with a placeholder value and created a stray copy in the home directory. The check cannot tell the testes site from another site on the same account (the host also serves production), so the secret must name the testes site.
- **The smoke** (`.github/scripts/testes-smoke.php`, copied to a scratch directory and removed afterwards) boots the real WordPress and checks that the plugin is active, that `Plugin::VERSION` on the host equals the deployed commit, and that the three tables exist. A boot that stops early, such as `wp_die()` on an unreachable database, fails rather than passing on exit code 0. A timeout only warns, because the rsync already succeeded.
- **Schema changes reach testes without an activation**: `Migrator::maybeMigrate()` runs on `plugins_loaded` whenever the stored version differs or the stored `wp_tmq_schema_revision` is behind `Schema::REVISION`. `develop` keeps the released version for a whole batch, so **a schema change bumps `Schema::REVISION`** in the same PR, or it reaches testes only at the release (#186).
- **It is an alarm, not a gate**: it runs after the merge. Anything that must block a merge belongs in CI.

## Quality gates

These run in CI on every PR and on pushes to `main` and `develop`:
- PHPUnit `unit` and `integration` suites on PHP 8.3 and 8.4, the floor (8.3) and the newest. `composer.json` pins `config.platform.php` to the floor, so Composer resolves dev dependencies as if it ran there and none can quietly require a newer PHP.
- The functional suite against a real WordPress and MySQL (`phpunit.functional.xml.dist`), on the latest WordPress and on **the declared floor**: the `floor` leg reads `Requires at least` from the plugin header, resolves it to that branch's newest patch release and swaps the WordPress test library to the same branch, so moving the floor moves the test. A floor nothing runs is a claim, not a requirement.
- **`PHPUnit (PHP 8.4, reverse order)`** runs the unit, integration and functional suites with `--order-by=reverse`, as Free Form Certificate does: a test that passes only because an earlier one left a global, an option or a hook behind fails there. Reset what a test changes in its set-up, never at the end of the test that changed it. Reproduce with the same command.
- **`suite-order.yml` runs the suites with `--order-by=random`** (#270) on every push to `develop`, weekly on Saturday at 04:00 Brasília (`0 7 * * 6`) and on demand, never on a pull request: an **alarm, not a gate**, because a fixed order only shows the dependencies it happens to break. A failure opens one issue per failing test, or comments on the open one, carrying the seed; replay it with `--order-by=random --random-order-seed=<seed>`, and fix the test that reads state it did not set in its own pull request.
- PHPStan, and PHPCS with WPCS and PHPCompatibilityWP.
- ESLint over `assets/js` and Stylelint over `assets/css` (`npm run lint`).
- **Verify minified assets are up to date**: CI runs `npm run build` and fails when an `assets/**/*.min.*` file changes or appears. Run `npm run build` after editing any file under `assets/css` or `assets/js`, and commit the `.min` and `.map` beside it.
- **JS tests (Vitest)**: `tests/js/*.test.js` under jsdom, failing below the line floor in `vitest.config.mjs` (same ratchet rule as the PHP floor). Scripts load through `runScript()` in `tests/js/helpers.js`, which runs them under their real file name so V8 attributes coverage, and `installJquery()` binds real jQuery and resolves its ready event, which jsdom has already fired. jsdom has no layout: assert on `css('display')`, never `:visible`.
- `composer validate --strict` and `composer audit --locked`.
- **Coverage (PHP 8.3)**: the unit, integration and functional suites each write a `.cov` file, and `bin/coverage-merge.php` fails when the merged line coverage falls below `COVERAGE_FLOOR_LINES` in `tests.yml`. The rule is the same in the four plugins (Free Form Certificate, Total Mail Queue, Email Signature Generator, Institutional Email) and in Site PWA, for this floor and the JS one: **a floor is the highest of 90%, the measured figure minus 5 points, and its current value.** So it is never below 90%, never more than 5 points behind what is measured, and never lowered — the one exception is an honest re-measure after deleting covered product code, recorded beside the floor. Raise it in the PR that delivers the gain, and only once the measured figure is above it. The figure counts what each test's `@covers` names, so a test that runs code it does not declare adds nothing to it. So:
  - **declare the class, not the method** (`@covers \TotalMailQueue\Cron\BatchProcessor`, never `…::run`): a method-level annotation drops the private helpers that method calls, which hid a fifth of the batch processor;
  - **declare every class the test exercises on purpose**, such as the cron lock in a cron-flow test, but not the incidental ones every request touches (options, schema);
  - **a test whose subject is a partial goes without the annotation**, saying why in its docblock: the `src/admin/docs/` topics and `default-html.php` are included files, which no annotation can name.

**A test is seen to fail before it is trusted.** A new test is checked against the code it covers: break that line (drop the guard, flip the comparison, change the constant), run the test and see it fail, then restore the code and see it pass. The PR's Tests section says what was broken and which test caught it. When a change touches existing code, break the changed lines the same way, and a test that stays green is fixed in the same PR; the rest of the suite is not rewritten for its own sake. Two judgements keep this honest: a change that alters no behaviour (an equivalent mutant) is not a gap, and a value is pinned as a literal only when the number is a decision someone made (a 5-minute window, a 25-second timeout), never to freeze an incidental one.

Guards in the unit suite hold what nothing else reads:
- `PluginIdentityTest`: the version (header, `Plugin::VERSION`, `Stable tag`, a dated CHANGELOG section) and the PHP and WordPress floors (header, `readme.txt`, `composer.json`, the PHPCS `testVersion` and `minimum_wp_version`) agree.
- `ReadmeUpgradeNoticeTest`: the Upgrade Notice holds one entry, for the `Stable tag` version, in at most 300 characters, pointing at `CHANGELOG.md`, and the updater's own parser reads the same text. Rewrite it in every release PR.
- `SuppressionTest`: every `phpcs:ignore` / `phpcs:disable` names its sniffs and gives a reason of at least 15 characters after `--`, and every `@phpstan-ignore` names an identifier and a reason; the `-line` forms are refused. A reason says why this line is safe ("the plugin's own table, name from Schema"), never "same".
- `DistributionRootTest`: the root entries that survive `.distignore` are exactly the listed ones, and `bin/build-release-zip.sh` stages the zip outside the checkout; a new root file is either listed or excluded.
- `CommentLanguageTest`, Free Form Certificate's under the same name (#270): no comment in a PHP, JS or CSS file, and no i18n source string, carries two distinct Portuguese words; a Portuguese span that is data the sentence operates on goes in quotes or backticks. Its self-check recounts the files with a second traversal and the i18n calls with a regex, so a scan that reads nothing fails.
- `FakeCredentialStandardTest`, Free Form Certificate's under the same name (#270): every literal given to a credential-like key in `tests/`, `.github/scripts/` and the workflows starts with `fake-` (the scan is `tests/Support/FakeCredentialLiterals.php`), so a pasted real secret fails CI. It sees presence, never truth; its self-check recounts the files in scope.

**A test that reads the clock must not assume a fixed offset from code that snaps to a boundary.** The scheduler and `SmtpRepository` defer a capped account to the next local midnight, so "now + the cadence" fails in the last minutes of the day (#146), and a midnight read once before the call fails when the clock crosses it during the test. `FunctionalTestCase::nextLocalMidnight()` is read before and after the call, and either answer is accepted. The audit of every clock-reading test is in #151; re-run it when a new boundary appears (a month, a quota window).

**The full suites run in CI, not locally.** Before a push, run the tests you touched (`--filter`), the guards the touched paths name, PHPStan and PHPCS on the touched files, and the JS tests and lints when a script or a sheet changed. CI runs every suite in its declared order and reversed, and gates the merge, so a whole local run adds minutes and no evidence; run one only to reproduce a failure CI reported, with the same command. The commands, locally:

```bash
composer install && npm ci
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
# The functional suite needs MySQL. A cloud session's container has MariaDB with no
# service unit, so `service mariadb start` fails; the environment's setup script starts
# it with mysqld_safe and the CI credentials (root / root). If it is down:
(nohup mysqld_safe >/dev/null 2>&1 &)
bash bin/install-wp-tests.sh wp_tmq_tests root root 127.0.0.1 false latest
vendor/bin/phpunit -c phpunit.functional.xml.dist
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpcs
npm run lint
npm run test:coverage
npm run build   # after editing assets/css or assets/js
```

## Admin stylesheet

`assets/css/admin.css` loads on the plugin's own screens only.
- **Colours.** Every colour is a `--tmq-*` token from its `:root` block. The `:root.tmq-dark-mode` block redefines colour tokens only, because dark is light overridden, not a second set.
- **The dark class.** `Admin\Assets::darkModeScript()` puts the class on `<html>` from the Dark Mode setting. There is no `prefers-color-scheme` in the CSS: the operating system is consulted only when the setting is "auto".
- **Free Form Certificate decides the theme when it is active** (#164). `Assets::darkMode()` reads `ffc_settings['dark_mode']` whenever `FFC_VERSION` is defined, and the local field renders disabled with "Controlled by Free Form Certificate". A disabled field posts nothing and the form's save replaces the whole option, so a hidden input carries the stored local value. Detection is at runtime; neither plugin requires the other.
- **The stylesheet guards**, Free Form Certificate's under this plugin's prefix and with its test names (#254). They read every sheet in `assets/css` through one parser, `tests/Support/CssSelectors.php`, a copy of Free Form Certificate's; the sheets and the dark block are listed in `tests/Support/CssPalette.php`, where a new sheet joins. `CssNamespaceAnchorTest`: every selector names something of the plugin's (`tmq-` or `tmq_`), and `:root` declares only `--tmq-*`. `CssTokenReferenceTest`: a colour literal lives only in a custom property, and every `var(--tmq-*)` without a fallback is declared. `DarkModeCssTest`: the dark block redefines every light colour and colours only, and every pair measures at least 4.5:1 in both themes, two ways: a curated `PAIRS` list, for pairs that inheritance creates, and a scan that measures every rule declaring `color` and a background together. Each scan has a self-check that fails when it reads nothing.
- **Icons.** They come from `Admin\Icons`: 24×24 stroke drawings painted as a `currentColor` mask. Every drawing is Free Form Certificate's, under FFC's name (`Core\Icons`, #221); a meaning FFC lacks joins FFC's registry first, then is copied here. No emoji, dashicon or one-off inline SVG stands in for one. The menu mark (`Icons::BRAND`) and the screenshot viewer's controls (`Icons::VIEWER`, copied into `screenshots.css`) come from it too.
- **Buttons.** Every button the plugin prints is `Admin\Button`: a `.tmq-btn` in one of Free Form Certificate's five categories, by what the action does (`primary` completes the form, `neutral` opens, tests or navigates, `create` adds, `caution` recomputes or switches off without losing data, `danger` deletes or replaces), with an icon class painted in `::before`, so a script that rewrites the label keeps it. A question before the action is `confirm`, printed as `data-tmq-confirm` and asked by `tmq-admin.js`; no markup carries an inline `onclick`. `ButtonTest` fails on a core `.button`, a `submit_button()` or an `onclick` under `src/`; the one exception is the WordPress-update notice, which shows on core screens where the family's sheet is not loaded. Core's own list-table controls (bulk Apply, pagination) stay core's.
- **Headings and cards.** Every heading on the plugin's screens is printed by `Icons::heading()`, so it carries an icon, and a form's sections are `tmq-box tmq-settings-card` cards like the Settings tab's. A list screen (Log, Retention, the SMTP accounts and Sources lists) holds its list in one `tmq-box tmq-list-card`, as Free Form Certificate's section pages do, and its heading carries the tab's icon. `AdminHeadingsTest` fails on a literal `<h2>`/`<h3>` under `src/admin/`, except the page title, the Export / Import group label and core admin notices.
- **CSS lives in files, never inline.** No `style=""` attribute, `<style>` or `wp_add_inline_style()`: `InlineStyleTest` freezes every occurrence per file with its reason, both ways (the scan is `tests/Support/InlineStyles.php`). What the plugin draws on every admin screen (the menu glyph, the WordPress-update notice) is in `assets/css/admin-chrome.css`, which loads after core's `admin-menu` sheet. Two exceptions, both because the value is not known until runtime: the e-mail template's inline styles (mail clients ignore a stylesheet) and the screenshot viewer's zoom `transform`.
- **Generated CSS.** The icon masks (`Icons::stylesheet()`) and the menu rules (`Menu::menuStylesheet()`) stay the single source, and their output is copied into `admin.css` and `admin-chrome.css` between `tmq-icons` / `tmq-menu` markers. `GeneratedCssTest` fails when a copy is stale; regenerate with `TMQ_UPDATE_GENERATED_CSS=1 vendor/bin/phpunit --filter GeneratedCss`, then `npm run build`.
- **Minified in production.** Every enqueue appends `Assets::suffix()`: `.min` normally, the readable source when `SCRIPT_DEBUG` is on. The zip ships both and leaves the source maps out.
- **The layout is Free Form Certificate's** (#221, rpgmem/ffcertificate#2486): the tab menu is its own sticky card, nothing boxes the menu and the panel together, cards are flat with the 8px corner, and nothing caps the width. The Settings tab adds a sticky side column whose Save names the settings form through `form=`; the other tabs have none, because each is its own page.
- **Tabs and submenus.** Each tab is its own submenu slug, listed once in `PluginPage::tabs()`. The submenus stay registered, so URLs and screen ids are stable, and `admin-chrome.css` hides them from the sidebar.

## Documentation

The Documentation tab is `Admin\Documentation`: one partial per topic under `src/admin/docs/`, listed in `Documentation::topics()`.
- **Documentation travels with the change, in the same PR.** A PR that changes what an administrator sees or configures (a tab, a setting, a default, a notice, a header, a filter) updates the topic that describes it, with its strings in the pt_BR catalogues.
- **Topics are grouped by tab, in the menu's order.** `Documentation::groups()` names the tabs each group documents and takes its title from the tab's own label, so the documentation reads the way the menu does, as Free Form Certificate's does. The quick navigation is a tree of those groups with a search box (`assets/js/tmq-docs.js`). On a wide screen it is a sticky column beside the topics, never a bar over them, so it cannot hide the text being read; on a narrow one it sits above the topics and scrolls away.
- **`DocumentationTest`** fails when a tab belongs to no group or to two, when the groups leave the menu's order, when a tab group's title is not the tab's label, when a listed topic file is missing, or when a file in `src/admin/docs/` is never shown. It proves a topic exists, never that it is right.
- **Name the labels the screen shows.** A topic quotes a button or field by the label the plugin prints, so the translated topic and the translated screen agree.
- **The old FAQ slug** (`PluginPage::TAB_FAQ`) stays registered and opens the documentation, so old links keep working. Notices link to the Troubleshooting topic.
- **Every option the plugin writes is deleted on uninstall.** `UninstallFootprintTest` reads each `update_option()` under `src/` and fails when the uninstaller does not delete it.
- **The `Fresh install (PHP 8.3)` job proves it against a real database** (#271). It activates the plugin into an empty WordPress on MariaDB, checks the three tables and that `dbDelta()` replays with no ALTER, seeds the site, plants what the seed cannot reach (an access-token transient, the updater's cache, an attachment), uninstalls, and fails on anything named `wp_tmq_`, `tmq_` or `total_mail_queue` that is left: option, transient, capability, user meta, event, table or uploads folder. `.github/scripts/fresh-install-check.php` holds the checks, and the plant phase is its positive control: the reader must see each kind before a zero means anything. Never run the uninstall against a symlinked checkout: it deletes the plugin's folder.

## Translations

`languages/` holds the `.pot`, and for pt_BR the `.po`, `.mo` and `.l10n.php`.
- **The `.pot` is extracted, never edited (#277).** After adding, changing or removing a translatable string, run `bash bin/i18n.sh` (needs GNU gettext): it extracts the `.pot` from the sources and the plugin header, merges it into each `.po` (keeping the translations, dropping entries no code uses), and compiles. Translate the new entries in the `.po`, by hand or in Loco, then run it again.
- **`php bin/compile-translations.php` compiles, and `bin/i18n.sh` ends with it.** It writes the `.mo` with `msgfmt --check` and the `.l10n.php` in the shape Loco writes it, so a catalogue saved from Loco and one compiled here are the same file. Never edit a compiled catalogue by hand: a fix that reaches one and not the other depends on which file WordPress loaded.
- **`bin/po-catalogue.php` is the one `.po` reader.** The compiler and the tests both use it, so they cannot disagree about what an entry is. `PoCatalogueTest` exercises the shapes on a synthetic file. It sits inside PHPStan's and PHPCS's paths like the plugin's own code (#153).
- **That shape is `wp i18n make-php`'s, byte for byte**, measured rather than assumed: WP-CLI run on the committed `.po` reproduces the committed `.l10n.php`. It reads the text domain from the `.po`'s `X-Domain` header, so keep that header. The other three plugins compile to the same shape.
- **`TranslationCatalogueAgreementTest`** fails when the three files disagree, in either direction, plurals form by form, or when the `.l10n.php` is not byte for byte what the compiler writes. Its self-check recounts the `.po`'s entries by a different route, so a reader that read nothing fails instead of passing.
- **`TranslationSourceCoverageTest`** compares the code with the catalogue, both ways: every text a translation call passes has a translated entry in each `.po` and an entry in the `.pot`, and every entry has a call site or is a plugin header field. A text built at run time fails too, because xgettext cannot extract it. The calls are read by their tokens (`tests/Support/I18nCalls.php`), so a body concatenated from literals counts; its self-check recounts the sources with `scandir()` and the calls with a regex over comment-stripped code. Before it, the hand-edited `.pot` had missed ten email bodies and kept 81 entries no code used.
- **`languages/readme-pt_BR.txt` is the readme "View details" shows a pt_BR administrator.** A PR that changes `readme.txt` updates it in the same PR. `PluginDetailsAssetsTest` holds the two to the same structure (tab sections, the count of other sections, the screenshot captions) and cannot see the content: a changed sentence in English passes CI with the translation still saying the old thing (#149).

## Code

- Namespace `TotalMailQueue`; no global functions.
- Escape on output; use `$wpdb->prepare()` for every query; check a nonce and a capability on every request entry point.
