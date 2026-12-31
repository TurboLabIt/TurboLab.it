"""
The state of the project's dependencies (Composer and Yarn). Run with `python3 -I`, from anywhere:

  deps.py status            the cooldown in force, whether vendor/ is there, and what the locks changed since the
                            last commit: each package, old → new
  deps.py lock-diff [REV]   the same list, against another commit (deps.py lock-diff HEAD~3)
  deps.py resolve-check     would a full Composer resolve work right now, and take plain versions? Tried on a copy
                            of composer.json in a temporary folder: nothing of the project is touched

On a dev box `scripts/cache-clear.sh` removes vendor/ and composer.lock BEFORE resolving again. When a security
release is younger than the cooldown, that resolve fails (the fix is held back, the older versions are blocked), and
the box is left without vendor/: resolve-check tells in advance.

A Composer package marked ⚠ moved to a version that is no plain bump: a dev or pre-release version (ours, turbolabit/*,
are dev-main by design), one older than before, or a Symfony one outside extra.symfony.require. The first two are what
a resolve takes in the minutes when only part of a release is past the cooldown and the advisories already block what
came before it (2026-11-30, 09:24-09:31 UTC: Symfony 7.4.24, 8.1.x-dev, 8.2.0-BETA2); the third is what a fresh
install keeps when Flex's filtered second run fails, which it does silently. A lock whose Symfony components sit on
more than one minor gets a ⚠ of its own: with extra.symfony.require at @stable nothing else holds them together, and a
resolve in the minutes when a new minor (or major) is only partly past the cooldown takes its .0 for some components
and keeps the previous one for the rest. Such a lock is never committed.
"""
import json, os, re, shutil, subprocess, sys, tempfile

PROJECT_DIR = os.path.abspath(os.path.join(os.path.dirname(os.path.realpath(__file__)), '..', '..', '..', '..'))

# Composer's stable releases: "v8.1.12", "3.31.1", "1.0.0-p1"; never "dev-main", "8.1.x-dev", "v8.2.0-RC1"
STABLE_RELEASE = re.compile(r'^v?\d+(?:\.\d+)*(?:-?(?:p|pl|patch)\d*)?$', re.I)


def fail(message: str, code: int = 1) -> None:
    print(f"FAILED: {message}", file=sys.stderr)
    sys.exit(code)


def shown(text: str) -> str:
    return re.sub(r'[\x00-\x08\x0b-\x1f\x7f-\x9f]', ' ', text)


def git_file(revision: str, path: str):
    """The file as it is in that commit; None when it isn't there."""
    result = subprocess.run(['git', '-C', PROJECT_DIR, 'show', f'{revision}:{path}'], capture_output=True)
    return result.stdout.decode('utf-8', 'replace') if result.returncode == 0 else None


def disk_file(path: str):
    try:
        with open(os.path.join(PROJECT_DIR, path), encoding='utf-8') as f:
            return f.read()
    except OSError:
        return None


def composer_packages(lock) -> dict:
    """name → "version (commit)" from a composer.lock's text."""
    if not lock:
        return {}
    try:
        data = json.loads(lock)
    except ValueError:
        fail("composer.lock isn't valid JSON: a merge conflict, or a hand edit?")
    packages = {}
    for package in data.get('packages', []) + data.get('packages-dev', []):
        reference = (package.get('source') or {}).get('reference') or (package.get('dist') or {}).get('reference') or ''
        version = package.get('version', '?')
        packages[package['name']] = version + (f" ({reference[:7]})" if version.startswith('dev-') else '')
    return packages


def yarn_packages(lock) -> dict:
    """name → "1.2.3" (or "1.2.3, 2.0.0" when several versions are installed) from a Yarn lock's text."""
    versions = {}
    for match in re.finditer(r'^  resolution: "?((?:@[^@/"]+/)?[^@"]+)@npm:([^"\n]+)"?$', lock or '', re.M):
        versions.setdefault(match.group(1), set()).add(match.group(2))
    return {name: ', '.join(sorted(found)) for name, found in versions.items()}


def changes(old: dict, new: dict) -> list:
    return [(name, old.get(name), new.get(name)) for name in sorted(set(old) | set(new))
            if old.get(name) != new.get(name)]


def release(version):
    """(8, 1, 12, 0) for a stable release; None for anything else, or for no version."""
    if not version or not STABLE_RELEASE.match(version):
        return None
    numbers = [int(n) for n in re.findall(r'\d+', version.split('-')[0])]
    return tuple(numbers + [0] * (4 - len(numbers)))


def symfony_pin():
    """(8, 1) when composer.json holds Flex's Symfony components to one minor ("8.1.*"); None otherwise (@stable)."""
    try:
        composer = json.loads(disk_file('composer.json') or '{}')
    except ValueError:
        return None
    constraint = ((composer.get('extra') or {}).get('symfony') or {}).get('require') or ''
    pinned = re.fullmatch(r'\s*v?(\d+)\.(\d+)\.\*\s*', str(constraint))
    return (int(pinned.group(1)), int(pinned.group(2))) if pinned else None


def concern(name: str, before, after, pin):
    """Why a Composer package's move is no plain bump: (kind, text), or None when it is one."""
    if after is None or name.startswith('turbolabit/'):
        return None
    new = release(after)
    if new is None:
        return 'unstable', 'not a stable release'
    old = release(before)
    if old is not None and new < old:
        return 'older', 'older than before'
    # Flex holds the components of symfony/symfony; the other symfony/* packages (flex, the bundles released on
    # their own, the polyfills, the contracts) have majors of their own, which never match the pin's
    if pin and name.startswith('symfony/') and new[0] == pin[0] and new[:2] != pin:
        return 'pin', f'outside extra.symfony.require ({pin[0]}.{pin[1]}.*)'
    return None


def mixed_symfony_minors(packages: dict):
    """The minors of Symfony's components, as text, when a lock (name → version) has them on more than one; None when
    they all share one. The components are the symfony/* packages within one major of symfony/framework-bundle's,
    which a release ships together: the others (flex, the contracts, the polyfills, the bundles released on their
    own) have majors of their own, far below. A patch release that skips some components is no mix: same minor."""
    anchor = release(packages.get('symfony/framework-bundle'))
    if anchor is None:
        return None
    minors = {}
    for name, version in packages.items():
        found = release(version) if name.startswith('symfony/') else None
        if found is not None and found[0] >= anchor[0] - 1:
            minors.setdefault(found[:2], []).append(name.removeprefix('symfony/'))
    if len(minors) < 2:
        return None
    return '; '.join(
        f"{major}.{minor}: {len(names)} ({', '.join(sorted(names)[:4])}{', …' if len(names) > 4 else ''})"
        for (major, minor), names in sorted(minors.items(), reverse=True))


def print_moved(moved: list, pin, limit=None) -> list:
    """Prints old → new for each package, ⚠ and the reason after those that aren't a plain bump (always printed);
    returns the concerns found, as (name, kind)."""
    found, printed = [], 0
    for name, before, after in moved:
        why = concern(name, before, after, pin)
        if why:
            found.append((name, why[0]))
        elif limit is not None and printed >= limit:
            continue
        printed += 1
        print(f"  {shown(name)}: {shown(before or 'new')} → {shown(after or 'removed')}" + (f"   ⚠ {why[1]}" if why else ''))
    if limit is not None and len(moved) > printed:
        print(f"  … and {len(moved) - printed} more")
    return found


def lock_diff(revision: str):
    """Prints what composer.lock and yarn.lock changed since that commit; returns how many packages moved, and the
    Composer packages whose move is no plain bump, as (name, kind)."""
    total, found = 0, []
    for path, parse in (('composer.lock', composer_packages), ('yarn.lock', yarn_packages)):
        old, new = git_file(revision, path), disk_file(path)
        if new is None:
            print(f"{path}: MISSING from the working tree" + (" (it is in the last commit)" if old else ''))
            continue
        moved = changes(parse(old), parse(new))
        total += len(moved)
        if not moved:
            print(f"{path}: " + ("new" if not old else "no package changed" if old != new else "as in the commit"))
            continue
        print(f"{path}: {len(moved)} package(s) changed")
        if path == 'composer.lock':
            found += print_moved(moved, symfony_pin())
            mixed = mixed_symfony_minors(parse(new))
            if mixed:
                print(f"  ⚠ Symfony's components on more than one minor: {mixed}")
                found.append(('symfony/*', 'mixed'))
        else:
            for name, before, after in moved:
                print(f"  {shown(name)}: {shown(before or 'new')} → {shown(after or 'removed')}")
    return total, found


def cmd_status() -> None:
    composer = json.loads(disk_file('composer.json') or '{}')
    period = ((composer.get('config') or {}).get('policy') or {}).get('cooldown', {}).get('period')
    gate = re.search(r'^npmMinimalAgeGate:\s*(\S+)', disk_file('.yarnrc.yml') or '', re.M)
    print(f"cooldown: Composer {period or 'NOT SET'}, Yarn {gate.group(1) if gate else 'NOT SET'}")
    vendor = os.path.isfile(os.path.join(PROJECT_DIR, 'vendor', 'autoload.php'))
    print("vendor/: " + ("installed" if vendor else "MISSING: a resolve failed, or it never ran. "
                         "`composer install` when composer.lock is there; otherwise see the skill"))
    installed = os.path.isfile(os.path.join(PROJECT_DIR, '.pnp.cjs'))
    print("Yarn: " + ("installed" if installed else "not installed (no .pnp.cjs)"))

    moved, found = lock_diff('HEAD')
    files = ['composer.json', 'composer.lock', 'package.json', 'yarn.lock', 'symfony.lock', '.yarnrc.yml']
    status = subprocess.run(['git', '-C', PROJECT_DIR, 'status', '--porcelain', '--', *files],
                            capture_output=True, text=True).stdout
    touched = [line[3:] for line in status.splitlines()]
    if found:
        marked = sum(1 for _, kind in found if kind != 'mixed')
        what = ([f"{marked} Composer package(s) marked ⚠ above"] if marked else []) + \
               (["Symfony's components on more than one minor"] if marked < len(found) else [])
        print(f"→ NOT A PLAIN BUMP: {' and '.join(what)}. Don't commit composer.lock. A dev, pre-release or older "
              "version, or Symfony's components on two minors, is what a resolve takes while part of a release is still "
              "in the cooldown; a Symfony version outside extra.symfony.require is what stays when Flex's filtered run "
              "fails (silently). `git checkout composer.lock && composer install` brings back what production runs; "
              "resolve-check says when a full resolve takes plain versions again")
    elif not touched:
        print("nothing to commit in the manifests or the locks")
    elif moved and not {'composer.json', 'package.json'} & set(touched):
        print(f"→ a lock bump ({', '.join(touched)}): commit it now, alone, as the tli-commit skill says")
    else:
        print(f"→ changed: {', '.join(touched)}. A manifest and its lock go in the same commit; if only version "
              "ranges moved it is a bump, otherwise it belongs with the code that needs the dependency")


def cmd_resolve_check() -> None:
    box = tempfile.mkdtemp(prefix='tli-resolve-check.')
    try:
        shutil.copy2(os.path.join(PROJECT_DIR, 'composer.json'), box)
        # no lock, no plugins, no scripts: what `composer install` does on dev after cache-clear.sh removed the lock
        resolve = ['composer', 'update', '--no-install', '--no-scripts', '--no-plugins', '--no-interaction',
                   '--no-progress']
        result = subprocess.run(resolve, cwd=box, capture_output=True, text=True, timeout=900)
        output = shown(result.stdout + result.stderr)
        if result.returncode == 0:
            locked = composer_packages(open(os.path.join(box, 'composer.lock'), encoding='utf-8').read())
            moved = changes(composer_packages(disk_file('composer.lock')), locked)
            pin = symfony_pin()
            kinds = [concern(name, before, after, pin) for name, before, after in moved]
            bad = sum(1 for why in kinds if why and why[0] != 'pin')
            # with a pin, Flex's second run of a fresh install holds every component on that minor (the notes below)
            mixed = None if pin else mixed_symfony_minors(locked)
            if bad or mixed:
                what = ([f"{bad} package(s) marked ⚠ (a dev or pre-release version, or an older one)"] if bad else []) + \
                       (["Symfony's components on more than one minor"] if mixed else [])
                print(f"A FULL RESOLVE WORKS RIGHT NOW, BUT IT ISN'T A PLAIN BUMP: {' and '.join(what)}, which is "
                      "what it takes while part of a release is still in the cooldown. Don't run "
                      "scripts/cache-clear.sh until this check passes cleanly: the lock it would leave can't be "
                      "committed.")
            else:
                print(f"OK: a full resolve works right now ({len(locked)} packages). Against today's composer.lock it "
                      f"would change {len(moved)} package(s)" + (':' if moved else '.'))
            print_moved(moved, pin, limit=60)
            if mixed:
                print(f"  ⚠ Symfony's components on more than one minor: {mixed}")
            outside = sum(1 for why in kinds if why and why[0] == 'pin')
            if outside:
                print(f"note: {outside} Symfony package(s) outside extra.symfony.require. This check runs without "
                      "Flex; on a fresh install Flex runs the install a second time, restricted to it, and that run "
                      "moves them back (when it can: if it fails, it does so silently, and status marks the lock)")
            if bad or mixed:
                sys.exit(1)
            return
        print("A FULL RESOLVE FAILS RIGHT NOW. Don't run scripts/cache-clear.sh on a dev box until it passes: it "
              "removes vendor/ and composer.lock first, and would leave the box without them.")
        problem = output[output.find('Problem 1'):] if 'Problem 1' in output else output[-1500:]
        print(problem.strip()[:2500])
        sys.exit(1)
    finally:
        shutil.rmtree(box, ignore_errors=True)


def main() -> None:
    command = sys.argv[1] if len(sys.argv) > 1 else ''
    if command == 'status' and len(sys.argv) == 2:
        cmd_status()
    elif command == 'lock-diff' and len(sys.argv) <= 3:
        revision = sys.argv[2] if len(sys.argv) == 3 else 'HEAD'
        if subprocess.run(['git', '-C', PROJECT_DIR, 'rev-parse', '--verify', '--quiet', f'{revision}^{{commit}}'],
                          capture_output=True).returncode != 0:
            fail(f"«{shown(revision)}» isn't a commit", 2)
        lock_diff(revision)
    elif command == 'resolve-check' and len(sys.argv) == 2:
        cmd_resolve_check()
    elif command in ('-h', '--help'):
        print(__doc__.strip())
    else:
        fail("usage: deps.py status | lock-diff [REV] | resolve-check", 2)


if __name__ == '__main__':
    main()
