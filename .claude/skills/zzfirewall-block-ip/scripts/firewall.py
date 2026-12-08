"""
Blocks addresses with zzfirewall, once it's certain that nobody real is behind them. Run with `python3 -I`, from
anywhere:

  firewall.py check ADDRESS [ADDRESS…]              who each address is, what it did, and a verdict: changes nothing
  firewall.py block ADDRESS [ADDRESS…] --why TEXT   the same check, then the ones that pass it go into zzfirewall's
                                                    blacklist: one commit, pushed to GitHub

The verdicts: BLOCK (nobody real is behind it), ASK (somebody may be: the user decides), NO (a trusted crawler, or
ours: never), DONE (blocked already). What can't be verified never ends in BLOCK.
"""
import argparse, collections, datetime, ipaddress, json, os, re, socket, subprocess, sys, tempfile, types
import urllib.request

SCRIPTS_DIR = os.path.dirname(os.path.realpath(__file__))
PROJECT_DIR = os.path.abspath(os.path.join(SCRIPTS_DIR, '..', '..', '..', '..'))
GITHUB = 'https://github.com/TurboLabIt/zzfirewall'
# a copy of the repository in this variable rehearses a block, push included, without touching the real one
REPOSITORY = os.environ.get('ZZFIREWALL_REPOSITORY') or GITHUB + '.git'
BLACKLIST = 'lists/blacklist.txt'
PROVIDERS = 'https://stat.ripe.net/data/prefix-overview/data.json?resource='

DAYS = 8        # how far back production's logs are read
ENOUGH = 50     # that many pages and not one image, style or script with them: nobody is reading

# the zzfirewall sets that let an address in; all the others drop it
LETS_IN = {'zzfw_Whitelist', 'zzfw_GoogleAll', 'zzfw_Claude'}

# trusted crawlers by the domain their machines are named in, beside the ones zzfirewall's whitelist holds
CRAWLERS = {
    'googlebot.com': 'Google', 'google.com': 'Google', 'search.msn.com': 'Bing', 'applebot.apple.com': 'Apple',
    'duckduckgo.com': 'DuckDuckGo', 'fbsv.net': 'Meta', 'linkedin.com': 'LinkedIn', 'twttr.com': 'X',
    'pinterest.com': 'Pinterest', 'yandex.com': 'Yandex', 'yandex.net': 'Yandex', 'yandex.ru': 'Yandex',
    'crawl.baidu.com': 'Baidu', 'crawl.baidu.jp': 'Baidu', 'seznam.cz': 'Seznam', 'qwant.com': 'Qwant',
    'archive.org': 'the Internet Archive',
}
# the user agents those crawlers have: without the network or the domain to prove it, anybody's
PROVABLE = re.compile(r'Googlebot|Mediapartners-Google|AdsBot-Google|bingbot|msnbot|Applebot|DuckDuckBot|LinkedInBot|'
                      r'facebookexternalhit|meta-external|meta-webindexer|Twitterbot|YandexBot|Baiduspider', re.I)
# user agents that nothing can prove, of visitors the site may want: link previews, feed readers, ads, AI, monitors
WELCOME = re.compile(r'Telegram|WhatsApp|Slack|Discord|reddit|Mastodon|Bluesky|Flipboard|GPTBot|OAI-SearchBot|ChatGPT|'
                     r'Claude|Perplexity|Amazonbot|CCBot|Feed|RSS|Inoreader|NewsBlur|proximic|TTD-Content|Criteo|'
                     r'GumGum|ias_crawler|Uptime|Pingdom|StatusCake|Let.s Encrypt', re.I)

# providers that rent machines. Anybody else may be a home or a mobile line. Not Cloudflare: people browse through it
HOSTING = re.compile(r'host|cloud(?!flare)|server|\bvps|dedicated|colo(?:cat|cross)|data.?cent|amazon(?:-|\.com)|'
                     r'hetzner|\bovh\b|contabo|digitalocean|linode|vultr|leaseweb|scaleway|ionos|netcup|alibaba|'
                     r'tencent', re.I)

LOG_LINE = re.compile(r'\S+ \S+ \S+ \[([^\] ]+)[^\]]*\] "(?:([A-Z]+) )?(\S*)[^"]*" (\d{3}) \S+ "[^"]*" "([^"]*)"')
PROBE = re.compile(r'/wp-(?:login|admin|content|includes)\b|/xmlrpc\.php|/\.(?:env|git|aws|ssh|svn)\b|etc/passwd|'
                   r'^/+(?:phpmyadmin|pma|phpinfo|cgi-bin|boaform|actuator|solr)\b|(?:\.|%2e){2}/', re.I)
FILE = re.compile(r'^/(?:build|bundles|immagini|images|assets)/|^/forum/(?:styles|assets|images|ext|download)/|'
                  r'^/manifest\.json$|\.(?:css|m?js|woff2?|ttf|ico|png|jpe?g|gif|webp|avif|svg|mp4|webm)$', re.I)
FEED = re.compile(r'^/(?:forum/(?:app\.php/)?)?feed\b')
# what the site's own JavaScript calls at every page: only a browser does
RUN_BY_SCRIPTS = {'/ajax/userbar', '/ajax/count-visit'}

Verdict = collections.namedtuple('Verdict', 'ip word reasons facts')


def fail(message: str, code: int = 1) -> None:
    sys.stdout.flush()      # what was printed so far comes first
    print(f"FAILED: {message}", file=sys.stderr)
    sys.exit(code)


def run(*command, given=None, timeout=180) -> subprocess.CompletedProcess:
    environment = {**os.environ, 'GIT_TERMINAL_PROMPT': '0', 'XDEBUG_MODE': 'off'}
    try:
        return subprocess.run(command, input=given, capture_output=True, encoding='utf-8', errors='replace',
                              timeout=timeout, env=environment)
    except (OSError, subprocess.TimeoutExpired) as error:
        return subprocess.CompletedProcess(command, 1, '', str(error))


def git(folder: str, *command, given=None) -> str:
    result = run('git', '-C', folder, *command, given=given)
    if result.returncode:
        fail(f"git {command[0]}: {result.stderr.strip()[-400:]}")
    return result.stdout.strip()


def addresses(given: list) -> list:
    """The addresses asked for, each once. Public IPv4 ones only, never a network: it would take in the neighbours."""
    found = []
    for text in given:
        try:
            ip = ipaddress.ip_address(text.strip(' ,;'))
        except ValueError:
            fail(f"«{text}» isn't an IP address" + (": single addresses, never a network" if '/' in text else ''), 2)
        if ip.version != 4:
            fail(f"{ip}: zzfirewall's lists hold IPv4 addresses only", 2)
        if not ip.is_global or ip.is_multicast:
            fail(f"{ip} isn't a public address", 2)
        if ip not in found:
            found.append(ip)
    return found


# ---- what is known of an address

def ask_production(ips: list) -> types.SimpleNamespace:
    """What production knows of the addresses, read-only (production.sh), with the login scripts/db-download.sh uses."""
    with open(os.path.join(PROJECT_DIR, 'scripts', 'db-download.sh'), encoding='utf-8') as f:
        remote = dict(re.findall(r'^(REMOTE_SERVER|REMOTE_SSH_USERNAME)=([\w.-]+)$', f.read(), re.M))
    login = f"{remote.get('REMOTE_SSH_USERNAME')}@{remote.get('REMOTE_SERVER')}"
    with open(os.path.join(SCRIPTS_DIR, 'production.sh'), encoding='utf-8') as f:
        script = f.read()
    answer = run('ssh', '-C', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10', login,
                 'sh', '-s', '--', str(DAYS), *map(str, ips), given=script)
    lines = answer.stdout.rstrip('\n').split('\n')
    if answer.returncode or lines[-1] != '@end':
        fail(f"can't read production's logs over SSH ({answer.stderr.strip()[-200:] or 'cut short'}): nothing can be "
             f"verified, so nothing is blocked")

    ours, sets, log = [], collections.defaultdict(set), collections.defaultdict(list)
    for line in lines[:-1]:
        mark, _, rest = line.partition(' ')
        if mark == '@own':
            ours.append(ipaddress.ip_network(rest, strict=False))
        elif mark == '@set':
            address, _, name = rest.partition(' ')
            sets[address].add(name)
        else:
            log[mark].append(line)
    return types.SimpleNamespace(ours=ours, sets=sets, log=log)


def ask_forum(ips: list):
    """The forum members seen at the addresses, from this dev copy's database (forum-members.php); None: can't tell."""
    result = run('php', os.path.join(SCRIPTS_DIR, 'forum-members.php'), *map(str, ips))
    try:
        return json.loads(result.stdout)['seen'] if result.returncode == 0 else None
    except (ValueError, KeyError):
        return None


def provider_of(ip) -> str:
    """Who announces the address to the Internet; '' when RIPE can't tell."""
    try:
        with urllib.request.urlopen(PROVIDERS + str(ip), timeout=20) as answer:
            owners = ', '.join(f"AS{owner['asn']} {owner['holder']}" for owner in json.load(answer)['data']['asns'])
            return re.sub(r'[^\x20-\x7e]', '?', owners)
    except (OSError, ValueError, KeyError, TypeError):
        return ''


def reverse_name(ip) -> tuple:
    """(name, proven). Anybody can name their address crawl.googlebot.com: it's proven when that name leads back to the
    address, which only the domain's owner can arrange. No name: ''. The lookup failed: None."""
    try:
        name = socket.gethostbyaddr(str(ip))[0].lower().rstrip('.')
    except socket.herror as error:
        return ('' if error.errno in (1, 4) else None), False       # 1, 4: it has no name; the others: couldn't ask
    except OSError:
        return None, False
    try:
        return name, str(ip) in {found[4][0] for found in socket.getaddrinfo(name, None, socket.AF_INET)}
    except socket.gaierror as error:
        return (None if error.errno == socket.EAI_AGAIN else name), False


def listed(ip, folder: str, path: str) -> str:
    """The heading under which a list of zzfirewall holds the address, by itself or in a network; '' if it doesn't."""
    heading, first_number = path, str(ip).split('.')[0] + '.'
    with open(os.path.join(folder, path), encoding='utf-8') as f:
        for line in f:
            if line.startswith('##'):
                heading = line.strip('# \n')
            elif line.startswith(first_number):
                try:
                    if ip in ipaddress.ip_network(line.split()[0], strict=False):
                        return heading
                except ValueError:
                    continue
    return ''


def place(path: str) -> str:
    """Where a request went, without what it may carry: a newsletter's token, a session, somebody's search."""
    parts = path.split('?')[0].split('/')
    if len(parts) < 3:
        return path.split('?')[0][:40]
    return f"/{parts[1]}/{parts[2] if parts[1] == 'forum' else '…'}"[:40]


def kind(method: str, path: str) -> str:
    bare = path.split('?')[0]
    if not path.startswith('/') or PROBE.search(path):
        return 'probes'
    if method == 'POST':
        return 'scripts' if bare in RUN_BY_SCRIPTS else 'forms'
    return 'files' if FILE.search(bare) else 'feeds' if FEED.match(bare) else 'pages'


def traffic(lines: list) -> types.SimpleNamespace:
    kinds, places, answers, agents, minutes = (collections.Counter() for _ in range(5))
    for line in lines:
        if match := LOG_LINE.match(line):
            moment, method, path, answer, agent = match.groups()
            kinds[kind(method, path)] += 1
            places[place(path)] += 1
            answers[answer] += 1
            agents[agent] += 1
            minutes[moment[:17]] += 1
    when = sorted(datetime.datetime.strptime(minute, '%d/%b/%Y:%H:%M') for minute in minutes)
    return types.SimpleNamespace(total=sum(kinds.values()), kinds=kinds, places=places, answers=answers, agents=agents,
                                 first=when[0] if when else None, last=when[-1] if when else None,
                                 busiest=max(minutes.values(), default=0))


# ---- the verdict

def never(ip, folder: str, ours: list, name, proven: bool) -> list:
    """Why the address must never be blocked: ours, or a trusted crawler's."""
    reasons = []
    if any(ip in network for network in ours):
        reasons.append("it's ours: production itself, the box this runs on, or production's own firewall whitelist")
    for path in ('lists/whitelist.txt', 'lists/autogen/whitelist.txt'):
        if heading := listed(ip, folder, path):
            reasons.append(f"zzfirewall's whitelist holds it: {heading}")
    if listed(ip, folder, 'lists/autogen/google.txt') and not listed(ip, folder, 'lists/autogen/google-cloud.txt'):
        reasons.append("it's Google's own network (Googlebot, AdSense…), not a customer of its cloud")
    if listed(ip, folder, 'lists/autogen/claude.txt'):
        reasons.append("it's Claude's crawler: zzfirewall has its own rules for it (ALLOW_CLAUDE)")
    for domain, owner in CRAWLERS.items():
        if proven and f'.{name}'.endswith(f'.{domain}'):
            reasons.append(f"it's {owner}: {name} leads back to it")
    return reasons


def already(ip, folder: str, sets: set) -> list:
    """How the address is blocked already."""
    heading = listed(ip, folder, BLACKLIST) or listed(ip, folder, 'lists/autogen/blacklist.txt')
    drops = sorted(sets - LETS_IN)
    reasons = [f"it's in zzfirewall's blacklist: {heading}"] if heading else []
    if drops:
        reasons.append(f"production drops it: {', '.join(drops)}")
    elif heading:
        reasons.append("production doesn't drop it yet: it takes the list at 12:50 every day")
    return reasons


def doubts(did: types.SimpleNamespace, name, provider: str, members) -> list:
    """Why somebody real may be behind the address."""
    reasons, pages, probes = [], did.kinds['pages'], did.kinds['probes']
    if not did.total:
        reasons.append(f"production hasn't seen it in {DAYS} days: is the address right?")
    elif pages + probes < ENOUGH and not (probes >= 5 and probes * 2 >= did.total):
        reasons.append(f"pages asked in {DAYS} days: {pages}, too few to tell a bot from a person")
    if did.kinds['scripts']:
        reasons.append("it runs the site's JavaScript: a browser, so maybe a person")
    if did.kinds['files']:
        reasons.append("it loads images, styles or scripts, as a person's browser does")
    if did.kinds['forms']:
        reasons.append("it sends forms: a login, a post, a search")
    if did.kinds['feeds'] * 10 >= did.total > 0:
        reasons.append("it reads the feeds: somebody's feed reader")
    if welcome := sorted({match.group() for agent in did.agents if (match := WELCOME.search(agent))}):
        reasons.append(f"it says it's a service the site may want, and that can't be proven: {', '.join(welcome)}")
    if did.answers['403'] * 10 >= did.total * 9 > 0:
        reasons.append(f"nginx refuses nearly everything it asks already ({did.answers['403']:,} of {did.total:,})")
    if not provider:
        reasons.append("RIPE can't tell whose network it is")
    elif not HOSTING.search(provider):
        reasons.append(f"{provider} isn't known here as a hosting provider: on a home or mobile line there's a person, "
                       f"often many, and tomorrow somebody else")
    if name is None:
        reasons.append("its reverse name couldn't be looked up: it may be a crawler's")
    if members is None:
        reasons.append("the forum's members couldn't be checked: this copy's database doesn't answer")
    for what, seen in (members or {}).items():
        reasons.append(f"a forum member was there ({what}: {seen['times']}, the last on {seen['last']})")
    return reasons


def judge(ip, folder: str, production: types.SimpleNamespace, forum) -> Verdict:
    (name, proven), provider, did = reverse_name(ip), provider_of(ip), traffic(production.log[str(ip)])
    no = never(ip, folder, production.ours, name, proven)
    done = already(ip, folder, production.sets[str(ip)])
    ask = doubts(did, name, provider, None if forum is None else forum.get(str(ip), {}))

    facts = [f"from   {name or 'no reverse name'}, {provider or 'network unknown'}"]
    if no:
        return Verdict(ip, 'NO', no + [f"AND YET {reason}" for reason in done], facts)
    if claims := sorted({match.group() for agent in did.agents if (match := PROVABLE.search(agent))}):
        facts.append(f"says   it's {', '.join(claims)}, but nothing proves it")
    if did.total:
        labels = {'pages': 'pages', 'files': 'images, styles and scripts', 'scripts': 'calls by the JavaScript',
                  'forms': 'forms', 'feeds': 'feeds', 'probes': 'attack probes'}
        counts = ', '.join(f"{did.kinds[what]:,} {label}" for what, label in labels.items())
        facts += [f"did    {did.total:,} requests from {did.first:%Y-%m-%d %H:%M} to {did.last:%Y-%m-%d %H:%M}, "
                  f"at most {did.busiest:,} a minute: {counts}",
                  "asked  " + ', '.join(f"{where} {times:,}" for where, times in did.places.most_common(6)),
                  "got    " + ', '.join(f"{answer} {times:,}" for answer, times in did.answers.most_common(6)),
                  *(f"as     {times:,} × {agent[:100]}" for agent, times in did.agents.most_common(3))]
        if len(did.agents) > 3:
            facts.append(f"       …and {len(did.agents) - 3:,} more user agents")

    if done:
        return Verdict(ip, 'DONE', done, facts)
    if ask:
        return Verdict(ip, 'ASK', ask, facts)
    return Verdict(ip, 'BLOCK', ["nobody real is behind it: a hosting provider's machine that loads no images, styles "
                                 "or scripts, no trusted crawler, no forum member"], facts)


def examine(ips: list, folder: str) -> list:
    """The verdict on each address, printed and returned."""
    production, forum = ask_production(ips), ask_forum(ips)
    verdicts = [judge(ip, folder, production, forum) for ip in ips]
    for verdict in verdicts:
        print(f"{verdict.ip}: {verdict.word}")
        for reason in verdict.reasons:
            print(f"  - {reason}")
        for fact in verdict.facts:
            print('    ' + re.sub(r'[^\x20-\x7e…×«»]', '?', fact))
        print()
    return verdicts


# ---- the block

def entries(text: str) -> collections.Counter:
    """The networks of a list, read the way zzfirewall reads it."""
    found = collections.Counter()
    for number, line in enumerate(text.split('\n'), 1):
        words = line.split()
        if words and not words[0].startswith('#'):
            try:
                found[ipaddress.ip_network(words[0], strict=False)] += 1
            except ValueError:
                fail(f"line {number} of {BLACKLIST} isn't an address: it would stop the whole firewall's update, on "
                     f"every server. Nothing committed")
    return found


def add(text: str, ips: list, why: str, like: str) -> str:
    """The list with the addresses in it: at the end, under a heading of their own, or where another entry is."""
    lines, today = text.rstrip('\n').split('\n'), datetime.date.today().isoformat()
    at, new = len(lines), ['', f"## {why}, {today}", *map(str, ips)]
    if like:
        at = next((number for number, line in enumerate(lines) if line.split()[:1] == [like]), None)
        if at is None:
            fail(f"{like} isn't in {BLACKLIST}")
        while at < len(lines) and lines[at].strip():
            at += 1
        new = [f"# {why}, {today}", *map(str, ips)]
    result = '\n'.join(lines[:at] + new + lines[at:]) + '\n'

    before, after = entries(text), entries(result)
    if after - before != collections.Counter(ipaddress.ip_network(ip) for ip in ips) or before - after:
        fail(f"{BLACKLIST} would change in more than these addresses. Nothing committed")
    return result


def block(ips: list, folder: str, options: argparse.Namespace) -> None:
    path, names = os.path.join(folder, BLACKLIST), ', '.join(map(str, ips))
    with open(path, encoding='utf-8', newline='') as f:
        text = add(f.read(), ips, options.why, options.like)
    with open(path, 'w', encoding='utf-8', newline='') as f:
        f.write(text)
    subject = f"Blacklist: {names if len(ips) < 4 else f'{len(ips)} addresses'}, {options.why}"
    if options.dry_run:
        print(f"{git(folder, 'diff', '-U1')}\n\n{subject}\n\nDRY RUN: nothing committed")
        return

    message = '\n\n'.join(filter(None, (subject, options.trailer))) + '\n'
    git(folder, 'commit', '-q', '-F', '-', '--', BLACKLIST, given=message)
    push = run('git', '-C', folder, 'push', '-q', 'origin', 'HEAD:main')
    if push.returncode:
        fail(f"the push was refused, so nothing is blocked: run it again if somebody pushed meanwhile.\n"
             f"{push.stderr.strip()[-400:]}")
    commit = git(folder, 'rev-parse', 'HEAD')
    if git(folder, 'ls-remote', 'origin', 'refs/heads/main').split()[:1] != [commit]:
        fail(f"pushed, but main isn't at {commit}: look at {GITHUB}/commits/main")
    if REPOSITORY != GITHUB + '.git':
        print(f"REHEARSAL, nothing is blocked: {names} went into commit {commit[:7]} of {REPOSITORY}")
        return
    print(f"Blocked: {names}\n{GITHUB}/commit/{commit[:7]}\n"
          f"Every server takes it at 12:50, or at once with `sudo zzfirewall` there")


def comment(text: str) -> str:
    """What goes in the list as a comment: on one line, or the rest would be read as addresses."""
    text = ' '.join(text.split()).strip('# .')
    if not text or not text.isprintable() or len(text) > 120:
        raise argparse.ArgumentTypeError("a few words, 120 characters at most")
    return text


def main() -> None:
    parser = argparse.ArgumentParser(description="Blocks addresses with zzfirewall, once they're verified")
    commands = parser.add_subparsers(dest='command', required=True)
    checking = commands.add_parser('check', help="who each address is, what it did, and a verdict")
    blocking = commands.add_parser('block', help="the same check, then block the ones that pass it")
    for command in (checking, blocking):
        command.add_argument('addresses', nargs='+', metavar='ADDRESS')
    blocking.add_argument('--why', required=True, type=comment, help="what they did, in English: public")
    blocking.add_argument('--like', metavar='ENTRY', help="the entry of the list they go under: the same client's")
    blocking.add_argument('--approved', action='append', default=[], metavar='ADDRESS', help="an ASK, after a yes")
    blocking.add_argument('--trailer', type=comment, help="the attribution line of the commit")
    blocking.add_argument('--dry-run', action='store_true', help="show the change, commit nothing")
    options = parser.parse_args()

    ips = addresses(options.addresses)
    with tempfile.TemporaryDirectory(prefix='zzfirewall-') as folder:
        clone = run('git', 'clone', '-q', '--depth', '1', '--branch', 'main', REPOSITORY, folder)
        if clone.returncode:
            fail(f"can't clone {REPOSITORY}: {clone.stderr.strip()[-300:]}")
        verdicts = examine(ips, folder)
        if options.command == 'check':
            return

        approved = addresses(options.approved)
        passed = [each.ip for each in verdicts if each.word == 'BLOCK' or (each.word == 'ASK' and each.ip in approved)]
        if passed:
            block(passed, folder, options)
        left = [f"{each.ip} ({each.word})" for each in verdicts if each.word in ('ASK', 'NO') and each.ip not in passed]
        if left:
            print(f"NOT blocked: {', '.join(left)}")
            sys.exit(3)


if __name__ == '__main__':
    main()
