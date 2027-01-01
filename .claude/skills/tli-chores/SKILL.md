---
name: tli-chores
description: >-
  The big maintenance of TurboLab.it, done by parallel agents in up to 5 hours: every Composer and Yarn package to its
  very latest version and the Symfony recipes; errors, warnings, deprecations and PHPStan's and Rector's
  findings out of the project and of everything else we maintain (the turbolabit/* packages, webstackup, the zz*
  tools); docs/ checked against the code; memory notes moved into the skills and CLAUDE.md, and both made leaner; the
  missing functional tests. Use this skill whenever the user asks for the chores or for general upkeep: "tli-chores",
  "fai manutenzione", "manutenzione completa", "fai le pulizie", "aggiorna e sistema tutto", "run the chores"; or for
  one part of it done in depth ("ricontrolla tutti i docs", "ottimizza CLAUDE.md e le skill", "aggiungi i test che
  mancano"). Only when asked: it is long, expensive, and pushes by itself. For one package, one doc or one deprecation:
  tli-deps, tli-docs, tli-deprecations.
argument-hint: "[parts of it] [--hours N]"
effort: xhigh
---

# The chores

One run: open it, five rounds of agents, close it. You are the **lead**: you upgrade the dependencies, decide, commit and
report. The agents find, fix and prove; they never commit. `workflow.js` holds their briefs, `scripts/chores.py` the
clock, the copies and the checks.

What to do: `$ARGUMENTS`. If that is empty, what the user's message asks for: everything when it just asks for the chores,
otherwise only the rounds, or the lanes (`only`), that it names, with the same gate before every commit.

**What asking for a run says yes to**, for that run alone: every package at its latest version, ahead of the 5-day cooldown;
commits and pushes without asking, in all our repositories; agents at `xhigh`. **Not to**: anything on production, a
change that readers or authors would notice, reopening a settled choice.

## The rules of a run

- **Five hours at most**, a ceiling and not a target: nothing to do is a good result. `chores.py clock` says what may still
  start; a round that is too late isn't started, and the report says so.
- **The whole run is one turn.** The `effort` above lasts until the turn ends, and a workflow's notification would start
  another one at the session's own level. So don't end the turn to wait: `chores.py wait <lanes>` returns when their reports
  are in, or after 9 minutes: call it again. `clock` and `wait` print the effort in force; if it isn't `xhigh`, load this
  skill again. The agents get theirs from `workflow.js`.
- **Nobody answers questions.** In doubt leave it as it is and put it in the report.
- **Read a lane's report before believing it**, then look at its diff. You answer for what you commit.
- **Other sessions share the box.** What was uncommitted before the run isn't yours. The upgrade takes the site and the tests
  away for some minutes: if another session is testing or building (`ListAgents`, `ps`), let it finish first.

```bash
M=.claude/skills/tli-chores/scripts/chores.py
python3 -I $M start            # the folder, the clock, the copies, the workflow's arguments, the last run's report
python3 -I $M clock            # also gives each round its `stop`
python3 -I $M --help           # the rest
```

`start` says when a run is open already: after an interruption go on with that one, its `reports/` tells what is done.
Begin from what the last report left. Check the box (`tli-dev0-doctor`) and that a push would work (`git push --dry-run
origin main`): CLAUDE.md, "Infrastructure", says what to do when the key is missing.

## The rounds

```
Workflow({ scriptPath: '/var/www/turbolab.it/.claude/skills/tli-chores/workflow.js',
           args: { ...<what start printed>, stage: 'docs', stop: '<from clock>', context: '<below>' } })
```

| Round | `stage` and its lanes | You, meanwhile |
|---|---|---|
| 1 | `docs`: `docs-frontend`, `docs-publishing`, `docs-users`, `docs-infra` | the upgrade |
| 2 | `code`: `code-project`, `code-frontend`, `code-packages`, `code-webstackup`, `code-tools` (first `chores.py tools`) | the gate of round 1 |
| 3 | `tests`: `tests-authors`, `tests-readers` | the gate of round 2 |
| 4 | `memory`: one lane, `CLAUDE.md` is one text | the gate of round 3 |
| 5 | `verify`: `verify-lost`, `verify-true`, `verify-code` | the gate of round 4, the whole suite, PHPStan |

A round starts when the one before is in, you have read its reports and diffs, and `chores.py review` has frozen what it
changed: from then on the next lanes may edit the same files. Lanes that share no file needn't wait (`only`): those on the
other repositories start with round 1, the tests' while `code-frontend` still works. `context` is what the lanes can't
know: what the upgrade moved and what its release notes deprecate, files that aren't theirs, what earlier reports left for
them (`others`). To run a lane again, rename its old report first. What `verify` finds you fix, or you undo what caused
it. About fifteen agents, plus two readers at each gate: the report says what it took.

**One test posts for real** on the test channels: `ShareOnSocialTest::testShareOnSocialCommand`. It runs twice at most, once in
`code-project` and once at the end. All the others run as often as needed, on a `yarn build`: with the first line, in less
than two minutes even beside somebody else's heavy job (never stop that job; `-p` keeps the memory for it).

```bash
SYMFONY_DEPRECATIONS_HELPER=disabled XDEBUG_MODE=off php vendor/bin/paratest --bootstrap tests/bootstrap.php -p 5 --exclude-filter testShareOnSocialCommand
php bin/phpunit --filter testShareOnSocialCommand tests/ZZ_Commands/ShareOnSocialTest.php
```

## The upgrade

1. **Everything, ahead of the cooldown**: the `tli-deps` skill has the exact commands ("Everything ahead of the cooldown,
   through `scripts/cache-clear.sh`"). Run it in the background, with its output in a file, and read that file: the script
   exits 0 on errors too. Then `deps.py status`: a ⚠ lock isn't committed.
2. **What stayed behind**: `composer outdated --cooldown-period=0` and `yarn npm-check-updates --cooldown 0`. For each, who
   holds it back (`composer why-not`, a pin in `package.json`), and whether that reason still stands.
3. **The recipes**: `composer recipes --outdated`, then `composer recipes:update <package>`, one at a time. It wants nothing
   staged, and stages what it changes. What a recipe ships goes in as it is, even where we don't use it. A line of ours that
   differs stays when it has a reason (a comment, CLAUDE.md, a doc, `git log`), and goes when it was only the old recipe's.
   After each: `lint:container` and the smoke tests of what it configures.
4. **Read the release notes** of what moved by a minor or a major: what they deprecate goes in the `context` of round 2.
5. The tests of what moved, then the commits: the locks with their manifests, each recipe apart.

From here until the new versions are 5 days old, a plain `scripts/cache-clear.sh` on dev0 would go back or fail: the report
says so, with the day it ends (`deps.py resolve-check` tells).

## The gate: before every commit

The repositories are public, a push can't be undone, and this run moves private notes towards public files: this is where it
can do real damage. A bare lock bump has its own check, `deps.py status`.

1. Write the commit message, in `tli-commit`'s style. Then `chores.py review [--repo <dir>] --message <file> <path>…` with
   the paths of that commit, one subject at a time. It freezes the diff and the message in the run's folder, and compares them with this box's secrets
   and private notes. A `SECRET` never goes in. A `READ` you judge one by one.
2. `stage: 'private'` with `diffs: [<those files>]`: two readers who haven't written the text, one as an outsider, one knowing
   the private sources. One call takes the diffs of several commits.
3. **An objection wins unless you can show that it is public already.** A doubt means it stays out: what is useful and private
   goes in CLAUDE.md or stays in memory. Take the file out of the diff (`chores.py cut`), correct it on disk, and it goes
   through the next gate with what comes after; at the last gate, review it again.
4. Commit what was read, not what is on disk by now: the `tli-commit` helper with `--patch <that diff> --message-file <that
   message>`, run inside the repository it belongs to. If the diff no longer applies, somebody else has committed there: back
   to 1.

If something private went out all the same, it is the first line of the report, at once: a credential must be revoked,
rewriting history doesn't take it back.

## Committing the code round

- **The packages first**: commit and push each in its own repository, then `packages.py bump` and `relink` (the
  `tli-package-release` skill). The lock goes with the project code that needs it.
- **The server tools** from their clones in the run's folder, with the helper's `--branch` (`chores.py tools` prints each
  branch). They reach production with the next deploy and run as root there: read every line of those diffs yourself, and name
  each change in the report. What isn't proven stays out. After the push, `sudo git -C <copy> pull --ff-only` on
  each of dev0's installed copies (`/usr/local/turbolab.it/*`): the last run of the suite goes through them.
- **The project**: one commit per subject, with the doc it makes stale.

## Closing

At 20 minutes from the end, or when the rounds are over:

1. What is verified is committed. What isn't is set aside: `git diff` of those files into the run's folder, then put them back
   as they were, only those the run changed.
2. **What the run taught** about running it goes in this skill, and in its lanes' briefs.
3. `report.md` in the run's folder, then `chores.py close`: it lists sizes, commits, and anything left uncommitted.
4. **The reply**, in the user's language, short: what changed, for the site and for the servers; the major versions; until
   when `scripts/cache-clear.sh` must wait; what was found and not done; what only the user can do or decide (the deploy first);
   where the time went. `report.md` holds the same, plus what the next run should start from.
