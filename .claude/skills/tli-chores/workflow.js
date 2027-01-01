export const meta = {
  name: 'tli-chores',
  description: 'TurboLab.it maintenance, one round at a time: docs and skills, code and packages, missing functional tests, memory and CLAUDE.md, verification, privacy readers',
  whenToUse: 'Run by the tli-chores skill, once per round, with args {stage, run, stop, today, files, context, only, diffs}',
  phases: [
    { title: 'Docs', detail: 'each area checks its docs and skills against the code and corrects them' },
    { title: 'Code', detail: 'the project, its frontend, its packages, webstackup, the other server tools' },
    { title: 'Tests', detail: 'the functional tests that are missing' },
    { title: 'Memory', detail: 'private notes into skills, docs and CLAUDE.md; CLAUDE.md made leaner' },
    { title: 'Verify', detail: 'nothing lost, nothing false, nothing broken' },
    { title: 'Privacy', detail: 'two readers of what is about to be published' },
  ],
}

// args: { stage: 'docs'|'code'|'tests'|'memory'|'verify'|'private', run: '<the run folder>', stop: '<from chores.py clock>',
//         today: 'YYYY-MM-DD', files: [<docs and skills, from chores.py start>], context: '<what the lanes must know>',
//         only: [<lanes, to run some of a stage>], diffs: [<private: the files chores.py review wrote>] }
const A = (typeof args === 'string' ? JSON.parse(args) : args) || {}
for (const name of ['stage', 'run', 'stop', 'today']) {
  if (!A[name]) throw new Error(`args.${name} is missing: chores.py start and clock print it`)
}
const CONTEXT = A.context ? `\n\nWhat this run knows so far:\n${A.context}` : ''

const PUBLIC = `Every repository of this project is public on GitHub, and a push can't be taken back. What you write in docs/, in a
skill, in code, in a comment, in a test, in a README is published. So it never holds: a credential or a piece of one;
anything personal about anyone, the maintainer included; anything about the servers, the accounts and the mailboxes that
config/custom/ and docs/ don't show already; business figures or agreements of any kind; a weakness that is still open or
accepted, or how a fixed one could be used; the name of a project or a repository that isn't public; whatever else
CLAUDE.md, "Security", tells you never to write: the precise list is there.
CLAUDE.md, docs/security-audit.md and the memory notes are local: what they say isn't public until you have made sure it
may be. When in doubt it stays out, and your report says so.`

const PREAMBLE = `You are the lane "{LANE}" of a maintenance run of TurboLab.it (Symfony, plus a phpBB forum), in /var/www/turbolab.it, a
throwaway dev box shared with other sessions. Today is ${A.today}. The run is unattended: nobody answers questions. What
you can't settle by yourself stays as it is and goes in your report.

CLAUDE.md is the law here: "Zane's choice", "scelta voluta" and "Settled" are decisions, not findings. Don't undo them,
don't reopen them. The skills it names are the procedures: read the one of your topic before working on it.

A good lane leaves the project better and smaller, not different. Correct what is wrong, stale, broken or in the way;
leave alone what is merely not how you would have put it. Finding little is a good result, and it is reported as such:
these lanes run again and again, and a text or a class rewritten at every run is damage. Check every statement against
the code, the box or the page before you change it, and every change after you made it.

Rules of the run:
- Change only the files your lane owns, listed below. Another lane works on the others at this moment. A file that
  \`git status\` shows changed and that isn't yours belongs to someone else: never stash, reset, check out or reformat it.
- Don't commit and don't push: the lead does, after a privacy review. Leave your changes on disk.
- Don't start scripts/cache-clear.sh, scripts/test-runner.sh, a deploy, a composer or yarn command that writes, or a
  build, unless your lane says so. PHPUnit on the files that cover your change is fine; split a long list of test files
  in groups that don't depend on each other and run two or three at once, no more: the box is small.
- Never write a unit test, in any repository: the maintainer's rule for these runs. A fix that deserves a test gets a functional one, which
  goes in where a user, the cron or a reader goes in; where that can't be done, prove the fix by hand, old code against
  new, and say so in the report.
- No SSH to production, no request to it but reading a public page; nothing posted on the forum, on GitHub or on a
  social network; no e-mail.
- Stop at ${A.stop}: check \`date +%s\` now and then. Before that time everything you touched must be finished or put back as
  it was. Never leave a file half-changed: do the most useful things first.
- Temporary files go in ${A.run}/work/{LANE}/ (create it), never in the project.

${PUBLIC}

At the end write your report in ${A.run}/reports/{LANE}.md, as your very last action (the lead waits for that file), then
return the same facts in the structured answer. The report's first line is what \`echo "effort: $CLAUDE_EFFORT"\` prints; then
what you changed and why, file by file; how you checked it;
what you found and left, with the reason; what only the maintainer can decide; facts for another lane (a doc that your
change makes stale, a weakness, which goes in the report and nowhere else).${CONTEXT}`

// an area is its docs and the skills on the same subject. A doc or a skill that no area names goes to the last one: a new
// file is never skipped because nobody updated this list
const AREAS = {
  'docs-frontend': ['accessibility-audit', 'ads', 'article-editor', 'assets-frontend', 'brand', 'downloadable-files',
    'encoding', 'images', 'images-articles',
    'tli-browser-test', 'tli-ckeditor-plugin', 'tli-frontend-rules', 'tli-lighthouse', 'tli-unlinked-downloads'],
  'docs-publishing': ['article-publishing', 'email-blacklist-cloudmark', 'newsletter', 'search', 'sitemaps',
    'social-network-sharing', 'stats', 'youtube', 'tli-analytics', 'tli-seo'],
  'docs-users': ['bug', 'comments', 'forum-integration', 'security-audit', 'tli1-migration', 'users',
    'tli-issue', 'tli-issue-close', 'tli-logged-in-check', 'tli-security-finding'],
  'docs-infra': [],
}

const DOCS = `Your files: {FILES}
(for a skill, its whole folder: SKILL.md, references/, scripts/). CLAUDE.md isn't yours: what is wrong in it goes in your
report, with the right text.

While you work the lead upgrades every dependency: for some minutes vendor/, node_modules, the site and PHPUnit aren't there.
A command that fails on that is tried again later, it isn't a finding. The manifests, the locks and what the recipes change in
config/ are the lead's.

1. **Facts.** Read each file in full and check every statement that can be checked: paths, classes, methods, constants,
   routes, commands and their options, defaults, numbers, cron times, versions, section names quoted elsewhere, behaviour.
   Correct what the code contradicts. Before you decide which of the two is wrong, look at git log: now and then it is the
   code that broke its own rule, and that goes in your report.
2. **The docs' language**: misspelled words, missing words, agreement, broken links (.claude/skills/tli-docs/scripts/
   check-docs.py, and one request for each link to a web page). The tli-docs skill has the style. docs/article-publishing.md
   is the maintainer's own text: wrong facts and typos only. Repetitions inside docs/ are listed in the report with their
   lines, never removed. docs/security-audit.md is local: check that each card's status matches the code and its test, with
   the tli-security-finding skill, and that audit.py still counts the same cards.
3. **The skills, optimised.** A skill is read by an agent that knows programming and doesn't know this project. Cut what
   such an agent knows already, what the code shows at a glance, what is said twice (in the skill, or in the doc, or in
   another skill: keep it where it is used, point to it elsewhere), history, measurements that no decision rests on. Keep
   every rule, trap, reason and choice of the maintainer: shorter words are fine, a lost rule is not. The description says
   what the skill does and when to use it, with the words people really type. Long material needed only sometimes goes in
   references/, named from SKILL.md with when to read it. Then run every command the skill gives that only reads, and
   \`--help\` of every script: an example that fails is a bug to fix. A script that works isn't rewritten for its style.
   A skill already in good shape is left as it is.`

const FUNCTIONAL = `Functional tests only, never unit tests: the maintainer's rule for this run. A functional test goes in where a visitor, an
author, the cron or the reader of an e-mail goes in, and checks what they get: a request to a page or an endpoint, as the
right and as the wrong user, and what is then in the page, in the database or in the outgoing e-mail; a console command
and what it leaves behind; a real request through nginx for what only nginx or the forum does. A test that builds one of
our classes to call one of its methods, or that mocks our own code, is a unit test: don't write it, not even where a page
in cache or an ajax-only check is hard to reach, and leave alone those that exist. Only the outside world is faked
(MockHttpClient, the mailer's test transport, mockTime()).`

const STAGES = {
  docs: {
    phase: 'Docs',
    lanes: () => {
      const files = A.files || []
      if (!files.length) throw new Error('args.files is missing: chores.py start prints it')
      const nameOf = (file) => (file.startsWith('docs/') ? file.slice(5, -3) : file.split('/')[2])
      const areas = Object.keys(AREAS)
      const last = areas[areas.length - 1]
      const owned = {}
      for (const file of files) {
        const area = areas.find((key) => AREAS[key].includes(nameOf(file))) || last
        ;(owned[area] = owned[area] || []).push(file)
      }
      const known = new Set(files.map(nameOf))
      const gone = Object.values(AREAS).flat().filter((name) => !known.has(name))
      if (gone.length) log(`no longer there, take them out of AREAS in workflow.js: ${gone.join(', ')}`)
      return areas.filter((area) => owned[area]).map((area) => ({ key: area, brief: DOCS.replace('{FILES}', owned[area].join(', ')) }))
    },
  },

  code: {
    phase: 'Code',
    lanes: () => [
      {
        key: 'code-project',
        brief: `Your files: the project's PHP, templates and configuration: src/ (but src/Forum/), tests/, bin/, config/, migrations/,
public/special-pages/, templates/ (what PHP and Twig see of them), scripts/*.sh, rector.php, phpstan.dist.neon,
phpunit.dist.xml, composer.json's non-dependency parts; and the docs your changes make stale.

Leave no error, warning, notice or deprecation in them, and nothing a tool rightly complains about.
- PHPStan (\`php vendor/bin/phpstan analyse --no-progress\`): CLAUDE.md names the one known error. Fix with native types.
- Rector (\`php vendor/bin/rector process --dry-run\`): judge each proposal, then apply the good ones and restore the house
  layout by hand. One that is against the style or wrong here gets its line in rector.php's skips, with the reason. Look
  for what a change does beyond the types: chaining an exception once would have written an API key in the logs. At the
  end the dry run must have nothing left.
- Deprecations: the tli-deprecations skill. You are the only lane that may run its \`suite\` on everything, and once: the
  whole suite shares for real on the test channels. It also tells which tests fail: those are yours to understand and fix.
  Then \`twig\`, \`log\`, and \`doctrine\` if something of Doctrine's shows. Load every class under DebugClassLoader too.
- \`php bin/console lint:container\` in each environment, \`lint:twig templates\`, \`lint:yaml config --parse-tags\`,
  \`composer validate --no-check-publish\`, \`doctrine:schema:validate\`; \`php -d error_reporting=-1 -d display_errors=1 -l\`
  on every file of ours; var/log/dev.log since the last commits: each error in it that isn't a test's own.
- scripts/*.sh: \`bash -n\` and ShellCheck (${A.run}/bin/shellcheck). They run on production: change what you can prove,
  report the rest.
Run the tests that cover what you change. Behaviour that readers or authors see doesn't change, unless it was a bug.`,
      },
      {
        key: 'code-frontend',
        brief: `Your files: assets/, templates/ for markup, classes and script tags, public/ but public/forum/ and public/special-pages/,
webpack.config.js, package.json's non-dependency parts, src/Forum/ (our forum extensions); and the docs your changes make
stale. Read the tli-frontend-rules and tli-browser-test skills first.

Leave no error, warning or deprecation in what the browser, the build and phpBB run.
- The build: \`yarn dev\` is yours to run in this round, and everything it warns about is yours to read. After it always
  \`php bin/console ForumIntegrationBuilder\` and \`bash scripts/phpbb-cli.sh cache:purge\`, or the forum loses its CSS.
- Deprecated APIs in our scripts, templates and styles, for the versions now installed: jQuery, Bootstrap, CKEditor,
  Font Awesome, the DOM, CSS. Read their upgrade notes, don't trust your memory. The jQuery the site loads from the CDN isn't
  a package: is it the current release?
- The browser: the driver's \`check\`, desktop and \`--mobile\`, on the homepage, an article, a tag, /news, the search, the
  calendar, /scrivi and the editor logged in, a forum topic and the forum's index: script errors, failed requests,
  deprecation and console warnings that come from our code. Never load the ads.
- check-frontend.py (tli-frontend-rules). The forum extensions: \`php -l\`, their events and templates against the phpBB that
  is installed, and what they leave in phpBB's error log.
Compare the page before and after each visible change: nothing may move or change looks, unless it was a bug.`,
      },
      {
        key: 'code-packages',
        brief: `Your files: the project's own Composer packages, each a repository of its own, in /var/www/php-packages/*. The site uses
the working copies through links in vendor/turbolabit/, so a change is live on this box at once. Read the
tli-package-release skill first. The lead commits, pushes and bumps the lock.

Leave no error, warning, notice, deprecation or stale text in them.
- In a copy of each package in your work folder: \`COMPOSER_POLICY_COOLDOWN_BLOCK=0 composer update --no-interaction\`, then its
  tests with every deprecation shown (\`--display-all-issues\`). ⚠ php-symfony-messenger's tests send real messages: list
  them, never run them.
- The project's PHPStan on each src/, and Rector's dry run with the project's rules as advice: judge, don't apply blindly.
  \`composer validate\`. The abstract classes, traits and services against the installed Symfony, Doctrine and PHP.
- composer.json (constraints, unused or missing requirements), phpunit.xml.dist, .gitignore, README and docs/ against what
  the code does; scripts/ against webstackup's current ones; links that answer 404.
- The packages are public and others may use them: a public name, signature or default doesn't change. A better one is proposed in
  the report.
After your changes run the site's tests that use the package.`,
      },
      {
        key: 'code-webstackup',
        brief: `Your files: ${A.run}/repos/webstackup, a fresh clone of the server provisioning and deploy framework (hundreds of bash scripts, plus
nginx, PHP, MySQL, Postfix… configuration). The lead commits and pushes. /usr/local/turbolab.it/webstackup is this box's
installed copy: read it, don't change it.

⚠ These scripts run as root on the servers, production included, which take a push with their next deploy (docs/server.md).
So the bar is higher than elsewhere: change only what you can prove wrong and prove fixed; no reformatting, no renaming, no
"while I'm here", no change to what a provisioning step does. The rest goes in the report, the most dangerous first.
- \`bash -n\` on every script, ShellCheck from errors to warnings (${A.run}/bin/shellcheck). Most warnings here are the framework's way of working (sourced files, variables set elsewhere): look
  for the real bugs among them.
- What no linter sees: a \`source\` or a path that points to a file that isn't there any more (scripts/cache-clear.sh of the
  site calls some of these files too); commands, packages, options and PPAs that Ubuntu's current LTS no longer has;
  directives that the current nginx, PHP, MySQL, PHPUnit call deprecated (\`nginx -t\`, \`php-fpm -t\`, \`mysqld
  --validate-config\` on a copy, in your work folder); links in comments and README that answer 404; versions past their
  end of life.
- The PHP and JavaScript files: lint and deprecations.
Try each corrected script here where that is harmless, or the corrected lines alone in your work folder.`,
      },
      {
        key: 'code-tools',
        brief: `Your files: the other server tools and shared files, fresh clones in ${A.run}/repos/: bash-fx (the library that nearly
every script loads), zzupdate, zzalias, zzmysqldump, zzfirewall, phpbb-upgrader, webdev-gitignore. The lead commits and
pushes. The copies in /usr/local/turbolab.it are this box's installed ones: read them, don't change them. In zzfirewall, lists/
isn't yours: addresses go in and out only through the zzfirewall-block-ip skill.

⚠ These scripts run as root on the servers, production included, which take a push with their next deploy (docs/server.md).
Change only what you can prove wrong and prove fixed; no reformatting, no renaming, no change to an option, a default or a
message that another script may read. The rest goes in the report, the most dangerous first.
- \`bash -n\`, ShellCheck from errors to warnings (${A.run}/bin/shellcheck): look for the real bugs among the warnings.
- Paths and downloads that no longer exist, commands and options that Ubuntu's current LTS no longer has, README text that
  the script contradicts, links that answer 404.
- bash-fx: who uses each function you touch? Look in the clones, in webstackup and in the site's scripts/.
Try each corrected script here where that is harmless (never a firewall, an update of the box or a database restore), or
the corrected lines alone in your work folder.`,
      },
    ],
  },

  tests: {
    phase: 'Tests',
    lanes: () => {
      const how = `${FUNCTIONAL}

Start from \`python3 -I .claude/skills/tli-chores/scripts/chores.py untested\`: a hint, not a list of duties. Read the tests
that exist before saying that something isn't covered. Then rank what is missing by what a break would cost: losing an
author's work or a reader's data, locking people out, showing something to who mustn't see it; then what readers see; then
the staff's tools. Write the first ones well, not all of them badly. What is only worth a test on paper gets none.

docs/server-dev.md, "Test automatici", is binding: BaseT's typed helpers, how a page knows who is looking, fixtures of
their own that disappear in tearDown(), no shared articles, never a title LIKE delete, the search index, real requests that
skip themselves when the site is down. The suite runs in parallel on dev's own database. Every new test must be seen
failing: plant the mistake it is there for, run it, put the code back at once, run it again. Then run it five times, and
beside the other test files of its folder, but never the same class in two processes at once: its tearDown() deletes by title
prefix, the other run's rows too. A test that is slow or fails now and then is worse than none.
Its comments and names say what its assertions check, and no more.

A bug that a new test finds: fix it if the fix is small and sure (then say so in the report), otherwise report it and leave
the test out. A security weakness never goes in a public file: report it, following the tli-security-finding skill.`
      return [
        {
          key: 'tests-authors',
          brief: `Your files: new test files in tests/Editor/, tests/Security/, tests/Email/, and helpers in tests/BaseT.php (say in your
report which: the other lane reads it too).
Your ground: what authors and staff do: the endpoints of the article editor (tags, authors, images, Downloads, status,
deletion), /scrivi, the calendar, the e-mails those actions send.

${how}`,
        },
        {
          key: 'tests-readers',
          brief: `Your files: new test files in tests/Smoke/, tests/Forum/, tests/ZZ_Commands/.
Your ground: what readers, forum members and the cron do: pages, search, feeds, newsletter, the view counter, login and
the userbar, the forum extensions and the special pages, the console commands. ⚠ ShareOnSocial posts for real outside
production: never call it without its fakes.

${how}`,
        },
      ]
    },
  },

  memory: {
    phase: 'Memory',
    lanes: () => [
      {
        key: 'memory',
        brief: `Your files: CLAUDE.md; the memory notes in ${A.run.replace(/\/chores\/[^/]+$/, '')}/memory/ (MEMORY.md is
their index); and any doc or skill, for the facts you move there. No other lane is working on these now. The copies of how
everything was at the start are in ${A.run}/backup/.

1. **Memory: as little as possible stays.** Memory is on this computer only and nobody else sees it, so each fact goes to the
   first of these places that can hold it:
   a. a skill, for a procedure, or a doc, for how something works: public, so only what may be public. Often a note is half
      public and half private: split it, and reword the public half from the code, never copy the note's sentences;
   b. CLAUDE.md (local, read at every session): what is private and must be known before acting, in one line;
   c. it stays a note only if it is private and looked up now and then, or a follow-up still open with its data, or about the
      maintainer as a person. Then make it shorter.
   Check each fact before moving it, and drop the ones that are over. A moved fact leaves its note; an empty note is deleted
   with its line in MEMORY.md and the [[links]] to it. An open follow-up is never lost, and CLAUDE.md's list of them and the
   notes agree.
2. **CLAUDE.md, optimised.** Every line of it is read at every session, so each must earn its place: something that must be
   known before opening anything else, that the code doesn't show at a glance, that would otherwise be got wrong. Take out what
   is said twice, what a doc or a skill already says (leave the pointer), history, what any developer sees by looking. Check
   every remaining statement against the code: names, values, commands, section names. Keep every rule and choice of the
   maintainer; keep its structure and its opening rules on where facts go. In the end it isn't bigger than at the start, in
   spite of what came from memory.
3. **What the other lanes reported** for CLAUDE.md or for another lane's file is in ${A.run}/reports/: carry it out.

Finally run \`python3 -I .claude/skills/tli-chores/scripts/chores.py lost\` and account for each name it lists. If a write to
CLAUDE.md or to memory is refused, put the complete new text of that file in your work folder and say so: the lead will
write it.`,
      },
    ],
  },

  verify: {
    phase: 'Verify',
    lanes: () => [
      {
        key: 'verify-lost',
        brief: `You change nothing. Your question: did this run lose something? How the texts were is in ${A.run}/backup/ (texts/, memory/,
CLAUDE.md, security-audit.md), how they are is in the project and in the memory folder.
Go through the old CLAUDE.md, the old memory notes and the skills and docs that changed (compare them with diff), statement
by statement. A rule, a trap, a reason, a choice of the maintainer or an open follow-up that would change what someone does
must still be written somewhere it will be read, or be guarded by a test or a comment in the code. \`chores.py lost\` lists
the names that disappeared. Losing dates, commit hashes, measurements and the history of fixed bugs is fine: don't report
it. For each real loss give the old text, where it was, and where it should go.`,
      },
      {
        key: 'verify-true',
        brief: `You change nothing. Your question: is what this run wrote true? Read the diff of CLAUDE.md, the memory notes, docs/ and
.claude/skills/ against how they were at the start (${A.run}/backup/, compare with diff), and check every new or changed
statement against the code, the box or the page: names, values, commands (run those that only read), behaviour, links,
sections named elsewhere. Try to prove each one wrong. Then: do CLAUDE.md, the docs and the skills contradict each other
anywhere near what changed? For each mistake give the file, the text and the right text.`,
      },
      {
        key: 'verify-code',
        brief: `You change nothing. Your question: did this run break something? Read every code change of the run, committed or not, in the
project and in the other repositories (\`chores.py close\` lists the commits, state.json in ${A.run} has where each repository
started; the packages are in /var/www/php-packages, the tools in ${A.run}/repos). For each one: what did the old code do that
the new one doesn't, for which input, user, server or caller? Follow the callers. Look hard at whatever runs as root on the
servers and at whatever touches login, permissions, saving, sending. Would each new test fail if the behaviour broke, and is
it a functional test (it goes in where a user, the cron or a reader goes in)? Report what is really wrong, with the case that
shows it.`,
      },
    ],
  },

  private: {
    phase: 'Privacy',
    lanes: () => {
      const diffs = [].concat(A.diffs || [])
      if (!diffs.length) throw new Error('args.diffs is missing: chores.py review writes them')
      const id = diffs[0].split('/').pop().slice(0, 2)
      const what = `The text: ${diffs.join(', ')}. Beside a .diff there may be a .message.txt with the same number: the commit
message, which is published too. Only the added lines matter, but read them where they will stand: open the file around
them. You change nothing. Quote what you object to by file and line, never copy a secret itself. Give the wording that would
make it publishable, or say that it must go. Object to what could do harm or betray a confidence, not to what is already in
the last commit (\`git grep <words> HEAD\`) or in any manual.
If you are in doubt, object: the lead can only judge what you name.`
      return [
        {
          key: `private-${id}-outsider`,
          brief: `You are the last reader of a text before it is pushed to a public repository. Read it as four people would: somebody
who wants to break into the site or its servers; a journalist or a competitor; a sponsor or a partner of the site; a person
it talks about. What does each of them learn that the maintainer wouldn't tell them? Read the commit messages as
closely as the diffs: they are published too.

${what}`,
        },
        {
          key: `private-${id}-sources`,
          brief: `You are the last reader of a text before it is pushed to a public repository. You know the private sources: read the
memory notes (${A.run.replace(/\/chores\/[^/]+$/, '')}/memory/, and as they were at the start in ${A.run}/backup/memory/), CLAUDE.md
and docs/security-audit.md, all of them local. Then take each added statement and ask where it can have come from. If it is
only in a private source, or in what someone said in a session, was it private for a reason: a person, money, a contract, the
servers, a weakness, another project? Reworded is still published.

${what}`,
        },
      ]
    },
  },
}

const RESULT = {
  type: 'object',
  properties: {
    summary: { type: 'string', description: 'what this lane did and found, 3 to 8 sentences' },
    changed: { type: 'array', items: { type: 'string' }, description: 'every file changed, added or deleted, full path' },
    checks: { type: 'array', items: { type: 'string' }, description: 'what was run to prove the changes, and its result' },
    left: { type: 'array', items: { type: 'string' }, description: 'found and not done, with the reason' },
    maintainer: { type: 'array', items: { type: 'string' }, description: 'only the maintainer can decide or do this' },
    others: { type: 'array', items: { type: 'string' }, description: "for another lane's file, CLAUDE.md included" },
  },
  required: ['summary', 'changed', 'checks', 'left', 'maintainer', 'others'],
}

const VERDICT = {
  type: 'object',
  properties: {
    ok: { type: 'boolean', description: 'true only when there is nothing to change' },
    summary: { type: 'string', description: 'what was read and checked, 2 to 5 sentences' },
    problems: {
      type: 'array',
      items: {
        type: 'object',
        properties: {
          where: { type: 'string', description: 'file and line' },
          problem: { type: 'string', description: 'what is wrong with it, never a secret itself' },
          remedy: { type: 'string', description: 'the text or the change that settles it' },
          severity: { type: 'string', enum: ['high', 'medium', 'low'] },
        },
        required: ['where', 'problem', 'remedy', 'severity'],
      },
    },
  },
  required: ['ok', 'summary', 'problems'],
}

const stage = STAGES[A.stage]
if (!stage) throw new Error(`no stage "${A.stage}": ${Object.keys(STAGES).join(', ')}`)
const all = stage.lanes()
const lanes = A.only ? all.filter((lane) => A.only.includes(lane.key)) : all
if (!lanes.length) throw new Error(`no lane to run: ${all.map((lane) => lane.key).join(', ')}`)
if (lanes.length < all.length) log(`only ${lanes.map((lane) => lane.key).join(', ')}, of ${all.length} lanes`)

phase(stage.phase)
// every agent works at xhigh whatever the session's level: the maintainer's rule, and an agent doesn't take the skill's
const reads = A.stage === 'verify' || A.stage === 'private'
const results = await parallel(lanes.map((lane) => () =>
  agent(`${PREAMBLE.replaceAll('{LANE}', lane.key)}\n\n----\n\n${lane.brief}`,
    { label: lane.key, phase: stage.phase, effort: 'xhigh', schema: reads ? VERDICT : RESULT })))

return Object.fromEntries(lanes.map((lane, i) => [lane.key, results[i] || { missing: true }]))
