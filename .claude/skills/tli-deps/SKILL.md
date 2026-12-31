---
name: tli-deps
description: >-
  How third-party dependencies (Composer and Yarn) are added, updated and kept safe on TurboLab.it: always the
  latest stable release that is at least 5 days old, resolved on the dev box only and shipped to production
  through the lock files. Use this skill whenever composer.json, composer.lock, package.json or yarn.lock is
  involved: "add this package", "update the dependencies", "composer update", a lock file that changed by itself,
  a Dependabot alert or pull request, a dev box left without vendor/, or a deploy that failed on install. It
  carries a status report, a lock comparison and a check that tells whether a full resolve would work before
  anything is removed.
---

# Dependencies: latest stable, five days old, through the lock

Three rules, by the project's choice:

- **Always the latest stable version.** Never an old pin, never a version copied from somewhere else: check what
  is current and take that.
- **Nothing younger than 5 days.** A release that turns out to be compromised is usually pulled within days, so
  both package managers hold new releases back: `config.policy.cooldown.period` in `composer.json` and
  `npmMinimalAgeGate` in `.yarnrc.yml`. "Latest stable" therefore means the latest one past the cooldown. The
  period is settled: don't propose another.
- **Only the dev box resolves.** Production and staging install exactly what the lock files say, at every
  deploy. The cooldown and the choice of versions happen on dev; the lock carries the result.

`scripts/deps.py` shows where things stand:

```bash
D=.claude/skills/tli-deps/scripts/deps.py
python3 -I $D status           # the cooldown in force, vendor/ present or not, what the locks changed since the last commit
python3 -I $D lock-diff <rev>  # the same list of packages, old → new, against another commit
python3 -I $D resolve-check    # would a full Composer resolve work right now, and take plain versions? (on a copy)
```

All three mark with ⚠ a Composer package that moved to a version that is no plain bump, and a lock whose Symfony
components sit on more than one minor: below, "A resolve that passes, but isn't a bump".

## Locks that change by themselves

On a dev box the dependencies are re-resolved from scratch as part of normal work:

- `scripts/cache-clear.sh` removes `vendor/` and `composer.lock`, then installs: a full resolve, under the
  cooldown.
- The dev asset build (`scripts/build.sh`, `scripts/watch.sh` and `scripts/cache-clear.sh`, not a bare `yarn dev`)
  bumps the direct ranges in `package.json` and removes `yarn.lock` before installing. On purpose:
  `docs/assets-frontend.md`, "Cooldown delle dipendenze".

So `composer.lock` and `yarn.lock` showing new versions in `git status` is routine, whoever caused it. `status`
lists what moved. **Commit it at once, alone** (`composer update`, `yarn update` or `composer+yarn update`),
with `package.json` when its ranges moved too: the `tli-commit` skill. Don't leave it lying, and don't raise it
with the user. The exception is a package `status` marks ⚠: then the lock isn't committed at all (below).

## Adding or upgrading one

```bash
composer require vendor/package        # or: yarn add package
```

Both take the newest release past the cooldown by themselves. Then:

- **The manifest and its lock go in the same commit**, with the code that uses the dependency. A `package.json`
  committed without its `yarn.lock` makes the next deploy resolve on production, which is exactly what must not
  happen: if that resolve fails, the build stops and the deploy ends red.
- **A dependency that is added is used.** `sass`, `sass-loader` and `webpack-notifier` were removed because
  nothing called them: don't bring them back without wiring them up.
- **Nothing fetched is committed**: not `vendor/`, not a built asset, not a copy of a library. What the project
  needs is installed or generated at install time, from pinned versions.
- One of **our own packages** (`turbolabit/*`) is not a third-party dependency: the `tli-package-release` skill.
- **The polyfills PHP 8.5, ext-intl and ext-mbstring make useless are in `composer.json`'s `replace`**, so nothing
  installs them. `polyfill-php86` isn't there on purpose: it provides `SortDirection` until PHP 8.6.
- **jQuery is neither a Composer nor a Yarn package**, and the cooldown doesn't hold it: the `tli-frontend-rules` skill.

## Upgrading Symfony to a new minor

- **`extra.symfony.require` is `@stable`**: a resolve takes a new minor by itself once it is past the cooldown. To
  hold the project on one, set that minor there (`"8.2.*"`): Flex then keeps every Symfony component on it.
- **Compare with the newest patch of the current minor**, not with the installed one: some changes credited to the
  new minor were already in a patch.
- **`composer recipes:update`**, one recipe at a time. What a recipe ships stays as it ships it, even where the
  project doesn't use it, so that the next update applies cleanly.
- **Clear every environment's cache on the dev box**, the test one included (the test runner clears only dev's):
  `php bin/console cache:clear --env=test --no-optional-warmers`. Templates
  compiled on the old version break pages otherwise. A deploy removes `var/cache` by itself.
- **`APP_SECRET` must not be empty** in any environment: since 8.2 nothing derives it, and the Encryptor and the CSRF
  tokens break without it. In `MAILER_DSN` and `MAILER_DSN_NEWSLETTER`, `verify_peer` and `auto_tls` must be booleans.
- **An entry of `symfony.lock` whose package is no longer installed goes away without asking**, in a commit of its
  own: Flex never removes one. First check that the package really is gone (`composer show <package>` fails) and that
  the entry lists no `files` still on disk; keep Flex's format (4 spaces, unescaped slashes), then run
  `composer recipes`.
- **Taking a security release ahead of the cooldown is the maintainer's decision.** Then name only what is needed:
  `composer update "symfony/*" --no-cooldown`. Until its cooldown ends, a full resolve on dev fails: below.
- **Everything ahead of the cooldown, through `scripts/cache-clear.sh`**, is the maintainer's decision too; asking for
  the `tli-chores` skill is that decision, for that run alone. The variables below switch off the cooldown alone
  (advisories still block), but the script calls Composer and Yarn through `sudo`, which drops them, and resets `PATH`:
  only an exported function gets them through. Without it Composer resolves under the cooldown, Yarn refuses what
  npm-check-updates has just put in `package.json`, and the script still exits 0. For the next 5 days a plain
  `scripts/cache-clear.sh` would fail, or go back to older versions in a lock that can't be committed:
  `resolve-check` tells.

  ```bash
  (export COMPOSER_POLICY_COOLDOWN_BLOCK=0 YARN_NPM_MINIMAL_AGE_GATE=0 NPM_CHECK_UPDATES_COOLDOWN=0
   sudo() { /usr/bin/sudo --preserve-env=COMPOSER_POLICY_COOLDOWN_BLOCK,YARN_NPM_MINIMAL_AGE_GATE "$@"; }; export -f sudo
   python3 -I $D resolve-check && bash scripts/cache-clear.sh)
  ```

## When a resolve fails

**Composer, on a dev box, after a security release.** For up to 5 days after a fix is published, advisories
block every older version while the cooldown holds the fix back: no version satisfies both, and a full resolve
fails. `scripts/cache-clear.sh` has removed `vendor/` and the lock by then, and the box is left without them.

- Before running `scripts/cache-clear.sh`, or telling someone to: `python3 -I $D resolve-check`. It tries the
  same resolve on a copy of `composer.json` and says whether it passes and what it would change.
- If the box is already without `vendor/`: `git checkout composer.lock && composer install` brings back what
  production runs. Or `composer update --no-cooldown`, which takes the fix although it is young (`install` has
  no such option): then look at what it picked before committing the lock.

**A resolve that passes, but isn't a bump.** A release reaches Packagist a few packages at a time, over minutes, so
its cooldown also ends a few packages at a time. In between, the advisories already block what came before it, and
the resolver takes whatever else fits, an older major or a beta included: `minimum-stability` is `dev` (for our own
`dev-main` packages), so only the root requirements are held to stable releases. A second case: Flex applies
`extra.symfony.require` to a fresh install through a second run, filtered, and when that run can't resolve it fails
silently (Composer exits 0) and the first resolve stays, outside the constraint. A third: with
`extra.symfony.require` at `@stable` nothing holds the Symfony components together, so in the minutes when a new minor
(or major) clears the cooldown a resolve takes its `.0` for some components and keeps the previous minor for the rest.

`resolve-check`, `status` and `lock-diff` mark ⚠ a dev or pre-release version (ours aside), one older than before, a
Symfony version outside `extra.symfony.require`, and a lock whose Symfony components (the `symfony/*` packages within
one major of `framework-bundle`'s) sit on more than one minor; `resolve-check` then fails, and `status` says not to
commit. Wait until `resolve-check` passes cleanly; a lock already changed goes back with
`git checkout composer.lock && composer install`.

**Yarn** has no such lockout: it never drops a vulnerable version while resolving, so the fix simply arrives
with the first dev build after its cooldown. A release that is too young fails only when no older version fits
the range: widen nothing, wait.

**On a deploy**: a failed install or a failed build leaves the previous `public/build` in place and the site up,
and ends the deploy red. Read why it failed; the usual cause is a manifest committed without its lock.

## Alerts and pull requests

- **Dependabot security updates stay on.** That is settled too. An alert on a dependency of a dependency is
  normally fixed by the next dev build, which resolves everything again.
- **Every Dependabot pull request gets merged or closed**: closed when a dev build has already fixed the alert.
  One left open for 90 days pauses Dependabot's security updates for the whole repository, silently.
  `gh api repos/TurboLabIt/TurboLab.it/automated-security-fixes` tells whether they are paused.
- If alerts pile up, check that dev builds really run and really remove `yarn.lock` first.

## Settled, not to be proposed again

- **`minimum-stability` stays `dev`**: it is what lets our own packages in, which are never stable. The ⚠ marks of
  `deps.py` cover the risk.
- **One pair of Composer files.** A `composer-dev.json` with its own lock, for the local copies of our packages, was
  tried and dropped: the links `scripts/cache-clear.sh` makes took its place.

## Keep in mind

- **Composer puts `config.policy` in the lock's content hash** (since 2.11). Changing the cooldown therefore
  needs `composer update --lock --no-install --no-scripts --no-plugins --no-audit` in the same commit, or every
  install warns that the lock is out of date.
- **A lock diff is checked before it is committed**: versions, references, hashes. `lock-diff` shows the packages;
  a diff with conflict markers or a hand edit isn't a bump.
- Dependencies reach production with the deploy that follows the commit of the lock, not before.
