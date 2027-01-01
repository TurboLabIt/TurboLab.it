"""
The clock, the safety copies and the checks of a maintenance run (the tli-chores skill). Run with `python3 -I`, from
anywhere:

  chores.py start [--hours 5]      open a run: its folder, its deadline, copies of what git doesn't keep, where every
                                   repository stands; prints the arguments of the workflow and the last run's report
  chores.py clock                  time gone and left, the effort in force, the rounds that may still start
  chores.py wait LANE…             until those lanes have written their report, for 9 minutes at most
  chores.py tools                  clone the server tools this project maintains (webstackup, zz*…) into the run's folder,
                                   and put ShellCheck there too: nothing is installed on the box
  chores.py untested               routes, commands, special pages and forum extensions that no test names
  chores.py review [--repo DIR] --message FILE PATH…
                                   before a commit: freeze what it would publish, a diff and its message, in the run's
                                   folder, and tell what a script can see is private in it. The readers read that
                                   diff, and commit.py --patch commits it: later edits on disk don't get in
  chores.py cut DIFF PATH…         take those files out of a frozen diff (a reader objected): they stay on disk
  chores.py lost                   names the texts had at the start and none of them has now
  chores.py close                  sizes before and after, the commits of the run, what is still uncommitted

The run's folder is beside Claude Code's memory of this project, never in the repository: it holds private copies.
`review` compares the added lines with the private files of this box (.env*.local, credentials, memory, CLAUDE.md, the
security audit, private-terms.txt in the runs' folder) and never prints a secret, only where it comes from.

Exit codes: 0 fine, 1 failed or time is up, 2 usage, 3 `review` found something to read.
"""
import argparse, datetime, glob, json, os, re, shutil, subprocess, sys, tempfile, time
from urllib.parse import unquote, urlsplit

PROJECT_DIR = os.path.abspath(os.path.join(os.path.dirname(os.path.realpath(__file__)), '..', '..', '..', '..'))
CLAUDE_DIR = os.path.join(os.path.expanduser('~'), '.claude', 'projects', re.sub(r'[^A-Za-z0-9]', '-', PROJECT_DIR))
MEMORY_DIR = os.path.join(CLAUDE_DIR, 'memory')
RUNS_DIR = os.path.join(CLAUDE_DIR, 'chores')
PRIVATE_TERMS = os.path.join(RUNS_DIR, 'private-terms.txt')
PACKAGES_DIR = os.path.abspath(os.path.join(PROJECT_DIR, '..', 'php-packages'))
GITHUB = 'https://github.com/TurboLabIt/'
TOOLS = ('webstackup', 'bash-fx', 'zzupdate', 'zzalias', 'zzmysqldump', 'zzfirewall', 'phpbb-upgrader',
         'webdev-gitignore')
MAX_HOURS = 5
# round: (minutes its lanes may take, how many minutes before the end it may start at the latest). The second leaves
# room for what must follow it: a round that changes something is only worth starting if it can still be verified
ROUNDS = {'docs': (60, 120), 'code': (80, 140), 'tests': (45, 110), 'memory': (35, 80), 'verify': (25, 45),
          'private': (10, 15)}
CLOSING = 20            # the last minutes are for commits and the report: no lane works in them
KEEP_DAYS = 15          # after that a closed run keeps only its reports
WAIT_SECONDS = 540      # under the 10 minutes a foreground command may take


def fail(message: str, code: int = 1) -> None:
    print(f"FAILED: {message}", file=sys.stderr)
    sys.exit(code)


def shown(text) -> str:
    return re.sub(r'[\x00-\x1f\x7f-\x9f\ud800-\udfff]', '?', str(text))


def git(repo: str, *args, env=None, check=True) -> str:
    # the copies of the server tools belong to root, and git refuses those unless told
    result = subprocess.run(['git', '-c', f'safe.directory={repo}', '-c', 'core.quotePath=false', '-C', repo, *args],
                            capture_output=True, env=env, timeout=300)
    if check and result.returncode != 0:
        fail(f"git {' '.join(args[:3])}… in {repo}: {shown(result.stderr.decode('utf-8', 'replace').strip())[:400]}")
    # surrogateescape: a file that isn't UTF-8 comes out of a frozen diff byte for byte
    return result.stdout.decode('utf-8', 'surrogateescape') if result.returncode == 0 else ''


def read(path: str) -> str:
    try:
        with open(path, encoding='utf-8', errors='replace') as f:
            return f.read()
    except OSError:
        return ''


# ---- the run and its clock

def save(run: str, state: dict) -> None:
    with open(os.path.join(run, 'state.json'), 'w', encoding='utf-8') as f:
        json.dump(state, f, indent=1)


def runs() -> list:
    """Every run's folder and state, the oldest first."""
    found = []
    for path in sorted(glob.glob(os.path.join(RUNS_DIR, '20*', 'state.json'))):
        try:
            found.append((os.path.dirname(path), json.loads(read(path))))
        except ValueError:
            continue
    return found


def current() -> tuple:
    for run, state in reversed(runs()):
        if not state.get('closed'):
            return run, state
    fail("no run is open: `chores.py start`")


def at(epoch: float) -> str:
    return datetime.datetime.fromtimestamp(epoch).strftime('%H:%M')


def lasting(seconds: float) -> str:
    minutes = max(0, int(seconds // 60))
    return f"{minutes // 60}h{minutes % 60:02d}m"


def print_clock(run: str, state: dict) -> bool:
    """Prints where the run stands; False when its time is up."""
    now, end = time.time(), state['end']
    print(f"run {os.path.basename(run)}: {lasting(now - state['start'])} gone, {lasting(end - now)} left "
          f"(it ends at {at(end)})")
    effort, forced = os.environ.get('CLAUDE_EFFORT', ''), os.environ.get('CLAUDE_CODE_EFFORT_LEVEL', '')
    print(f"effort in force: {effort or 'unknown'}" + ('' if effort in ('', 'xhigh') else
          '  ⚠ not xhigh: the turn that loaded the skill has ended, or CLAUDE_CODE_EFFORT_LEVEL is set'
          + (f" ({shown(forced)})" if forced else '')))
    if now >= end:
        print("TIME IS UP: commit nothing more, write the report")
        return False
    for name, (minutes, latest) in ROUNDS.items():
        if end - now >= latest * 60:
            stop = min(now + minutes * 60, end - (5 if name == 'private' else CLOSING) * 60)
            print(f"  {name}: may start; its stop: \"{at(stop)} (epoch {int(stop)})\"")
        else:
            print(f"  {name}: too late to start")
    if end - now <= CLOSING * 60:
        print("CLOSING: commit what is verified, set the rest aside, write the report")
    return True


def repositories() -> dict:
    found = {'turbolab.it': PROJECT_DIR}
    for path in sorted(glob.glob(os.path.join(PACKAGES_DIR, '*', '.git'))):
        found[os.path.basename(os.path.dirname(path))] = os.path.dirname(path)
    return found


def texts() -> list:
    """The texts a run looks after, relative to the project: CLAUDE.md, the docs, the skills."""
    names = ['CLAUDE.md']
    for pattern in ('docs/*.md', '.claude/skills/*/SKILL.md', '.claude/skills/*/references/*.md'):
        names += sorted(os.path.relpath(p, PROJECT_DIR) for p in glob.glob(os.path.join(PROJECT_DIR, pattern)))
    return [name for name in names if os.path.isfile(os.path.join(PROJECT_DIR, name))]


def command_start(args) -> None:
    if not 0 < args.hours <= MAX_HOURS:
        fail(f"--hours: more than 0, and {MAX_HOURS} at most (the maintainer's limit)", 2)
    now = time.time()
    for run, state in runs():
        if state.get('closed'):
            if now - state['start'] > KEEP_DAYS * 86400:
                for name in ('backup', 'repos', 'review', 'work', 'bin'):
                    shutil.rmtree(os.path.join(run, name), ignore_errors=True)
        elif now < state['end']:
            print(f"a run is open already: {run}\nIt was interrupted, or another session is on it (ListAgents). "
                  "To go on with it: its reports/ says what is done, then:")
            print_clock(run, state)
            sys.exit(1)
        else:
            state['closed'] = 'abandoned'
            save(run, state)
            print(f"NOTE: the run {os.path.basename(run)} was never closed: look at its reports/ and at git status")

    run = os.path.join(RUNS_DIR, datetime.datetime.now().strftime('%Y-%m-%d_%H%M'))
    if os.path.exists(run):
        fail(f"{run} exists already: wait a minute")
    for name in ('backup', 'reports', 'review', 'repos'):
        os.makedirs(os.path.join(run, name))
    os.chmod(run, 0o700)

    backup = os.path.join(run, 'backup')
    for name in ('CLAUDE.md', 'docs/security-audit.md', 'composer.json', 'composer.lock', 'symfony.lock',
                 'package.json', 'yarn.lock'):
        if os.path.isfile(os.path.join(PROJECT_DIR, name)):
            shutil.copy2(os.path.join(PROJECT_DIR, name), backup)
    if os.path.isdir(MEMORY_DIR):
        shutil.copytree(MEMORY_DIR, os.path.join(backup, 'memory'))
    # the committed texts are in git, but another session may have uncommitted ones: the copy is what was on disk
    for name in texts():
        target = os.path.join(backup, 'texts', name)
        os.makedirs(os.path.dirname(target), exist_ok=True)
        shutil.copy2(os.path.join(PROJECT_DIR, name), target)

    state = {'start': now, 'end': now + args.hours * 3600, 'closed': None,
             'heads': {name: git(path, 'rev-parse', 'HEAD').strip() for name, path in repositories().items()},
             'dirty': git(PROJECT_DIR, 'status', '--porcelain=v1', '--untracked-files=all').splitlines()}
    save(run, state)

    print(f"run folder: {run}")
    print_clock(run, state)
    for name, path in repositories().items():
        lines = git(path, 'status', '--porcelain=v1').splitlines()
        if lines:
            print(f"NOT YOURS, uncommitted in {name} before the run: " + ', '.join(shown(l[3:]) for l in lines[:20]))
    print("\nworkflow arguments, for every round (add stage, stop and context):")
    print(json.dumps({'run': run, 'today': datetime.date.today().isoformat(),
                      'files': [n for n in texts() if n != 'CLAUDE.md']}))
    if not os.path.isfile(PRIVATE_TERMS):
        print(f"\nNOTE: no {PRIVATE_TERMS}: `review` can't look for names that only this box knows are private")
    previous = [r for r, s in runs() if s.get('closed') and os.path.isfile(os.path.join(r, 'report.md'))]
    print(f"\nlast run's report: {os.path.join(previous[-1], 'report.md')}" if previous else "\nno earlier report")


def command_clock(args) -> None:
    if not print_clock(*current()):
        sys.exit(1)


def command_wait(args) -> None:
    run, state = current()
    stop = min(time.time() + WAIT_SECONDS, state['end'])
    missing = list(args.lanes)
    while missing and time.time() < stop:
        missing = [lane for lane in missing if not os.path.isfile(os.path.join(run, 'reports', f'{lane}.md'))]
        if missing:
            time.sleep(5)
    print("all in" if not missing else f"still working: {', '.join(shown(lane) for lane in missing)}")
    if not print_clock(run, state):
        sys.exit(1)


def command_tools(args) -> None:
    run, state = current()
    clones = [subprocess.Popen(['git', 'clone', '--quiet', GITHUB + name + '.git', os.path.join(run, 'repos', name)])
              for name in TOOLS if not os.path.isdir(os.path.join(run, 'repos', name))]
    for clone in clones:
        clone.wait(timeout=600)
    for name in TOOLS:
        target = os.path.join(run, 'repos', name)
        if not os.path.isdir(target):
            print(f"{name}: NOT cloned")
            continue
        state['heads'].setdefault(name, git(target, 'rev-parse', 'HEAD').strip())
        print(f"{target}: {git(target, 'branch', '--show-current').strip()} at {state['heads'][name][:7]}")
    save(run, state)

    linter = os.path.join(run, 'bin', 'shellcheck')
    if not os.path.isfile(linter):
        work = tempfile.mkdtemp(prefix='tli-chores.')
        try:
            subprocess.run(['apt-get', 'download', '-qq', 'shellcheck'], cwd=work, capture_output=True, timeout=120)
            for package in glob.glob(os.path.join(work, '*.deb')):
                subprocess.run(['dpkg', '-x', package, work], capture_output=True, timeout=60)
            if os.path.isfile(os.path.join(work, 'usr', 'bin', 'shellcheck')):
                os.makedirs(os.path.dirname(linter), exist_ok=True)
                shutil.move(os.path.join(work, 'usr', 'bin', 'shellcheck'), linter)
        finally:
            shutil.rmtree(work, ignore_errors=True)
    print(linter if os.path.isfile(linter) else "ShellCheck: NOT there (apt-get download failed)")


# ---- what no test names

def command_untested(args) -> None:
    tests = {}
    for folder, _, names in os.walk(os.path.join(PROJECT_DIR, 'tests')):
        for name in names:
            if name.endswith('.php'):
                tests[name] = read(os.path.join(folder, name))
    everything = '\n'.join(tests.values())
    if not everything:
        fail("no tests found")

    def named(pattern: str) -> list:
        return [name for name, text in tests.items() if re.search(pattern, text)]

    result = subprocess.run(['php', 'bin/console', 'debug:router', '--format=json', '--no-ansi'], cwd=PROJECT_DIR,
                            capture_output=True, timeout=120)
    try:
        routes = json.loads(result.stdout)
    except ValueError:
        fail("debug:router gave no JSON: is vendor/ there?")

    print("ROUTES that no test names, neither by route name nor by address (a hint: check before believing it)")
    seen, unsure = 0, []
    for name, route in routes.items():
        if name.startswith('_') or name.startswith('app_test'):
            continue
        # the fixed parts of the address, in order on one line: "/ajax/editor/article/$id/delete"
        fixed = [part for part in re.split(r'\{[^}]*\}', route['path']) if part not in ('', '/', '-', '.')]
        if not fixed:
            unsure.append(name)
            continue
        first = re.escape(fixed[0].rstrip('/') if len(fixed) == 1 else fixed[0])
        address = first + ''.join(r'[^\n]{0,80}?' + re.escape(part) for part in fixed[1:])
        if not named(r'''['"]''' + re.escape(name) + r'''['"]''') and not named(address):
            print(f"  {name}  {route['method']}  {route['path']}")
            seen += 1
    print(f"  ({seen} of {len(routes)}" + (f"; no fixed address to look for: {', '.join(unsure)})" if unsure else ')'))

    print("COMMANDS that no test names")
    for path in sorted(glob.glob(os.path.join(PROJECT_DIR, 'src', 'Command', '*Command.php'))):
        name = os.path.basename(path)[:-len('.php')]
        if not named(r'\b' + name + r'\b'):
            print(f"  {name}")
    print("SPECIAL PAGES that no test names")
    for path in sorted(glob.glob(os.path.join(PROJECT_DIR, 'public', 'special-pages', '*.php'))):
        if not named(re.escape(os.path.basename(path)[:-len('.php')])):
            print(f"  {os.path.basename(path)}")
    print("FORUM EXTENSIONS that no test names")
    for path in sorted(glob.glob(os.path.join(PROJECT_DIR, 'src', 'Forum', 'ext-turbolabit', '*', 'composer.json'))):
        if not named(re.escape(os.path.basename(os.path.dirname(path)))):
            print(f"  {os.path.basename(os.path.dirname(path))}")


# ---- before a commit: what is private

EMAIL = re.compile(r'[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+')
ADDRESS = re.compile(r'(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?![\w.])')
URL = re.compile(r'https?://[^\s)>\]"\'`]+')
MONEY = re.compile(r'(?:€|\$|£)\s?\d[\d.,]*|\d[\d.,]*\s?(?:€|euro\b|EUR\b|USD\b)')
LOCAL_PATH = re.compile(r'(?<![\w/])/(?:home|root|var/log|var/backups|etc|mnt|data)/[\w./-]{4,}')
WORDS_IN_A_ROW = 8


def secrets() -> dict:
    """value -> where it comes from, for every credential found where the site and the
    command-line tools usually keep one."""
    found = {}

    def add(value, where):
        value = str(value).strip().strip('"\'')
        if len(value) < 8 or value.lower() in ('disabled', 'localhost', 'turbolabit'):
            return
        found.setdefault(value, where)
        if '://' in value:
            try:
                parts = urlsplit(value)
                for part in (parts.password, parts.username):
                    if part and len(part) >= 8:
                        found.setdefault(part, where)
                        found.setdefault(unquote(part), where)
            except ValueError:
                pass

    def walk(node, where):
        if isinstance(node, dict):
            for key, value in node.items():
                walk(value, f"{where}, {key}")
        elif isinstance(node, list):
            for value in node:
                walk(value, where)
        elif isinstance(node, str) and not node.startswith('https://'):
            for line in node.splitlines():
                add(line, where)

    settings = glob.glob(os.path.join(PROJECT_DIR, '.env*.local')) + glob.glob('/etc/turbolab.it/*.conf')
    for path in settings:
        # the project's own configuration, linked there, is public
        if os.path.realpath(path).startswith(os.path.join(PROJECT_DIR, 'config') + os.sep):
            continue
        for line in read(path).splitlines():
            match = re.match(r'\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.+)', line)
            if match:
                add(match.group(2), f"{os.path.basename(path)}, {match.group(1)}")
            elif os.path.basename(path).startswith('account-'):
                add(line, os.path.basename(path))
    config = os.path.expanduser('~/.config')
    for line in read(os.path.join(config, 'gh', 'hosts.yml')).splitlines():
        if match := re.match(r'\s*\w*token\s*:\s*(\S+)', line):
            add(match.group(1), "gh's login")
    for path in glob.glob(os.path.join(PROJECT_DIR, 'var', '*credentials*.json')) + \
            glob.glob(os.path.join(PROJECT_DIR, 'var', '*', '*token*.json')) + \
            [file for file in (os.path.join(PROJECT_DIR, 'auth.json'), os.path.join(config, 'composer', 'auth.json')) if os.path.isfile(file)]:
        try:
            walk(json.loads(read(path)), os.path.relpath(path, PROJECT_DIR))
        except ValueError:
            continue
    return found


def words(text: str) -> list:
    return re.findall(r'[^\W_]+', text.lower())


def rows(text: str) -> set:
    found = words(text)
    return {' '.join(found[i:i + WORDS_IN_A_ROW]) for i in range(len(found) - WORDS_IN_A_ROW + 1)}


def added_lines(diff: str) -> dict:
    """file -> [(line number, text)] of what the diff adds. The hunks' own counts say where each one ends: an added
    line that looks like a header must not hide what follows it."""
    found, path, number, old, new = {}, None, 0, 0, 0
    for line in diff.split('\n'):
        if old > 0 or new > 0:
            if line.startswith('+'):
                found.setdefault(path, []).append((number, line[1:]))
                number, new = number + 1, new - 1
            elif line.startswith('-'):
                old -= 1
            elif not line.startswith('\\'):
                number, old, new = number + 1, old - 1, new - 1
        elif line.startswith('+++ '):
            name = line[4:].strip().strip('"')
            path = name[2:] if name.startswith('b/') else name
        elif match := re.match(r'@@ -\d+(?:,(\d+))? \+(\d+)(?:,(\d+))? @@', line):
            old, number, new = int(match.group(1) or 1), int(match.group(2)), int(match.group(3) or 1)
        elif line == 'GIT binary patch':
            print("NOTE: a binary file is in it: open it, no reader can judge it from the diff")
    return found


def diff_of(repo: str, paths: list) -> str:
    """What a commit of those paths, as they are on disk, would publish. The shared index isn't touched."""
    work = tempfile.mkdtemp(prefix='tli-chores.')
    try:
        env = dict(os.environ, GIT_INDEX_FILE=os.path.join(work, 'index'))
        git(repo, 'read-tree', 'HEAD', env=env)
        for path in paths:
            tracked = git(repo, 'ls-files', '--', path, env=env)
            if not os.path.exists(os.path.join(repo, path)) and not tracked:
                fail(f"{shown(path)}: no such file, on disk or in the last commit", 2)
            # an ignored file is refused by git itself, with its reason
            git(repo, 'add', '--all', '--', path, env=env)
        # in the form commit.py --patch takes: no renames, binary files whole
        return git(repo, 'diff', '--cached', '--no-color', '--no-ext-diff', '--no-renames', '--binary',
                   '--src-prefix=a/', '--dst-prefix=b/', 'HEAD', env=env)
    finally:
        shutil.rmtree(work, ignore_errors=True)


def command_review(args) -> None:
    run, _ = current()
    repo = os.path.abspath(args.repo) if args.repo else PROJECT_DIR
    paths = [os.path.relpath(os.path.join(repo, path), repo) for path in args.paths]
    if any(path == '.' or path.startswith('..') for path in paths):
        fail("name the files or the folders to publish, inside the repository", 2)
    diff = diff_of(repo, paths)
    if not diff.strip():
        fail("nothing to publish: those paths are as in the last commit")
    message = read(os.path.abspath(args.message))
    if not message.strip():
        fail(f"{shown(args.message)} is missing or empty: the message is published too", 2)

    # after the highest, not how many: with one deleted, a count would write over another
    frozen = [os.path.basename(path) for path in glob.glob(os.path.join(run, 'review', '*.diff'))]
    number = max((int(name.split('-')[0]) for name in frozen), default=0) + 1
    target = os.path.join(run, 'review', f'{number:02d}-{os.path.basename(repo)}.diff')
    with open(target, 'w', encoding='utf-8', errors='surrogateescape', newline='') as f:
        f.write(diff)
    added = added_lines(diff)
    message_file = target[:-len('.diff')] + '.message.txt'
    with open(message_file, 'w', encoding='utf-8') as f:
        f.write(message)
    added['(the commit message)'] = list(enumerate(message.split('\n'), 1))
    print(f"for the readers, and then for commit.py --patch: {target}\nits message, for --message-file: {message_file}")
    print(f"{len(added) - 1} file(s) with added lines, {sum(len(lines) for lines in added.values())} lines")

    public = {}

    def is_public(value: str) -> bool:
        """Already in the last commit of the repository it would go to, or of the project."""
        if value not in public:
            # through stdin: while git runs, its arguments can be read by every user of the box, and this may be a secret
            public[value] = any(subprocess.run(
                ['git', '-c', f'safe.directory={where}', '-C', where, 'grep', '-qIF', '-f', '-', 'HEAD'],
                input=value.encode('utf-8', 'surrogateescape'), capture_output=True, timeout=120).returncode == 0
                for where in {repo, PROJECT_DIR})
        return public[value]

    found = []
    hidden = secrets()
    notes = {os.path.basename(path): read(path) for path in glob.glob(os.path.join(MEMORY_DIR, '*.md'))}
    notes['docs/security-audit.md'] = read(os.path.join(PROJECT_DIR, 'docs', 'security-audit.md'))
    # CLAUDE.md is local, but its rules may well go public: only its addresses, amounts and paths are looked for
    sources = {**notes, 'CLAUDE.md': read(os.path.join(PROJECT_DIR, 'CLAUDE.md'))}
    noted = {}
    for name, text in sources.items():
        for pattern, kind in ((EMAIL, 'an e-mail address'), (ADDRESS, 'an IP address'), (URL, 'an address'),
                              (MONEY, 'an amount of money'), (LOCAL_PATH, 'a path of a server')):
            for value in pattern.findall(text):
                noted.setdefault(value.rstrip('.,;:'), (kind, name))
    sentences = {}
    for name, text in notes.items():
        for row in rows(text):
            sentences.setdefault(row, name)
    terms = []
    for line in read(PRIVATE_TERMS).splitlines():
        if line.strip() and not line.startswith('#'):
            pattern, _, why = line.partition('  #')
            try:
                terms.append((re.compile(pattern.strip(), re.I), why.strip() or 'private on this box'))
            except re.error as error:
                print(f"NOTE: private-terms.txt, a line that is no pattern: {error}")

    # what our public texts say already, wherever they say it: a link or a rule that the notes quote too isn't a leak
    public_rows = rows(git(PROJECT_DIR, 'grep', '-hI', '', 'HEAD', '--', 'docs', '.claude'))
    for path, lines in added.items():
        for number, text in lines:
            for value, where in hidden.items():
                if value in text and not is_public(value):
                    found.append(f"SECRET {path}:{number}: a value of {where}")
            for value, (kind, name) in noted.items():
                if value and value in text and not is_public(value):
                    found.append(f"READ {path}:{number}: {kind} that is in {name}: {value}")
            for pattern, why in terms:
                if pattern.search(text):
                    found.append(f"READ {path}:{number}: a private term ({why})")
        # sentences run over several lines, so the file's added text is read as one
        known = public_rows | rows(git(repo, 'show', f'HEAD:{path}', check=False))
        copied = [row for row in rows('\n'.join(text for _, text in lines)) if row in sentences and row not in known]
        for name in sorted({sentences[row] for row in copied}):
            sample = next(row for row in copied if sentences[row] == name)
            found.append(f"READ {path}: words copied from the private {name}: \"{sample}…\" "
                         f"({sum(1 for row in copied if sentences[row] == name)} runs of {WORDS_IN_A_ROW} words)")
    for line in found:
        print(shown(line))
    if found:
        print(f"{len(found)} to read. A SECRET never goes in. A READ is private in one place of this box: publish it only "
              "if it is harmless by itself, and say why in the report")
        sys.exit(3)
    print("a script sees nothing private in it: now the readers (the workflow's stage \"private\")")


def command_cut(args) -> None:
    if not os.path.isfile(args.diff):
        fail(f"no such file: {shown(args.diff)}", 2)
    with open(args.diff, encoding='utf-8', errors='surrogateescape', newline='') as f:
        parts = re.split(r'(?m)^(?=diff --git )', f.read())
    kept, cut = [], []
    for part in parts:
        header = part.split('\n', 1)[0]
        gone = [path for path in args.paths if header == f'diff --git a/{path} b/{path}']
        cut += gone
        if part and not gone:
            kept.append(part)
    if set(args.paths) - set(cut):
        fail(f"not in that diff: {', '.join(shown(path) for path in set(args.paths) - set(cut))}", 2)
    if not kept:
        fail("nothing would be left: don't commit it")
    with open(args.diff, 'w', encoding='utf-8', errors='surrogateescape', newline='') as f:
        f.write(''.join(kept))
    print(f"out: {', '.join(cut)}; {len(kept)} file(s) left. Does the message still tell the truth?")


# ---- what got lost, and the end

def names_in(text: str) -> set:
    return {name.strip() for name in re.findall(r'(?<!`)`([^`\n]{4,120})`(?!`)', text)}


def command_lost(args) -> None:
    run, _ = current()
    before = {}
    for folder, _, files in os.walk(os.path.join(run, 'backup', 'texts')):
        for name in files:
            path = os.path.join(folder, name)
            before[os.path.relpath(path, os.path.join(run, 'backup', 'texts'))] = read(path)
    for path in glob.glob(os.path.join(run, 'backup', 'memory', '*.md')):
        before['memory/' + os.path.basename(path)] = read(path)
    before['docs/security-audit.md'] = read(os.path.join(run, 'backup', 'security-audit.md'))
    now = '\n'.join([read(os.path.join(PROJECT_DIR, name)) for name in texts()]
                    + [read(path) for path in glob.glob(os.path.join(MEMORY_DIR, '*.md'))])
    total = 0
    for name, text in sorted(before.items()):
        gone = sorted(n for n in names_in(text) if n not in now)
        if gone:
            total += len(gone)
            print(f"{name}: " + ' · '.join(shown(n) for n in gone))
    print(f"{total} names are in no text any more. Each was either wrong or stale (say which), or its fact is lost: "
          "the copy is in " + os.path.join(run, 'backup'))


def command_close(args) -> None:
    run, state = current()
    print("size, start ➡ now (KB)")
    old = os.path.join(run, 'backup')

    def size(paths) -> int:
        return sum(os.path.getsize(path) for path in paths if os.path.isfile(path))

    for label, then, now in (
            ('CLAUDE.md', [f'{old}/CLAUDE.md'], [f'{PROJECT_DIR}/CLAUDE.md']),
            ('memory', glob.glob(f'{old}/memory/*'), glob.glob(f'{MEMORY_DIR}/*')),
            ('docs/', glob.glob(f'{old}/texts/docs/*.md'), glob.glob(f'{PROJECT_DIR}/docs/*.md')),
            ('SKILL.md files', glob.glob(f'{old}/texts/.claude/skills/*/SKILL.md'),
             glob.glob(f'{PROJECT_DIR}/.claude/skills/*/SKILL.md'))):
        print(f"  {label}: {size(then) / 1024:.1f} ➡ {size(now) / 1024:.1f}  ({len(then)} ➡ {len(now)} files)")

    folders = {**repositories(), **{n: os.path.join(run, 'repos', n) for n in TOOLS}}
    for name, head in state['heads'].items():
        path = folders.get(name, '')
        if not os.path.isdir(path):
            continue
        log = git(path, 'log', '--format=%h %an: %s', f'{head}..HEAD', check=False).splitlines()
        for line in log:
            print(f"  {name} {shown(line)[:150]}")
        unpushed = git(path, 'log', '--format=%h', '@{upstream}..HEAD', check=False).split()
        if unpushed:
            print(f"  ⚠ {name}: not pushed: {' '.join(unpushed)}")
        dirty = [line for line in git(path, 'status', '--porcelain=v1', '--untracked-files=all').splitlines()
                 if name != 'turbolab.it' or line not in state['dirty']]
        if dirty:
            print(f"  ⚠ {name}: uncommitted, and not there at the start: " + ', '.join(shown(l[3:]) for l in dirty[:30]))
    if not os.path.isfile(os.path.join(run, 'report.md')):
        fail(f"the report comes first, the next run starts from it: write {run}/report.md, then close again")
    state['closed'] = time.time()
    save(run, state)
    print(f"closed after {lasting(state['closed'] - state['start'])}: {run}")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('start').add_argument('--hours', type=float, default=MAX_HOURS)
    commands.add_parser('clock')
    commands.add_parser('wait').add_argument('lanes', nargs='+', metavar='LANE')
    commands.add_parser('tools')
    commands.add_parser('untested')
    review = commands.add_parser('review')
    review.add_argument('--repo')
    review.add_argument('--message', required=True)
    review.add_argument('paths', nargs='+', metavar='PATH')
    cut = commands.add_parser('cut')
    cut.add_argument('diff', metavar='DIFF')
    cut.add_argument('paths', nargs='+', metavar='PATH')
    commands.add_parser('lost')
    commands.add_parser('close')
    args = parser.parse_args()
    globals()[f'command_{args.command}'](args)


if __name__ == '__main__':
    main()
