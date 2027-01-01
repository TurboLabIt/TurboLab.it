#!/usr/bin/env python3
"""
Search Console's pages over two periods, grouped the way this site is built: guides, news, forum topics, tag pages,
the homepage, the rest. An article is counted once by its ID, whatever addresses its title gave it over time.

  python3 -I compare.py --before 2025-11-06:2025-12-03 --after 2026-11-05:2026-12-02
                        [--type web] [--min-impressions 300] [--top 15] [--filter 'query=@windows' ...]
                        [--without t=14396 ...]

It prints, for each period:
  - clicks, impressions, CTR and average position by kind of page, and of guides and forum together: the news, which
    come and go, can hide how those two are doing. --without leaves out a topic (t=14396) or an article (A5126) whose
    moment of fashion would do the same;
  - the CTR at the same position: the pages with at least --min-impressions in both periods whose average position
    moved by 0.5 or less, by kind and by position band. With the position held, a CTR change is the results page
    (AI answers, other features) or the snippet, not the ranking: the measure of the AI erosion;
  - the pages that lost and gained most clicks, with their position and CTR.

Article kinds come from dev0's copy of the database (format 1 a guide, 2 news), read with a SELECT. Search Console
caps a page table at 25,000 rows: the rows with clicks are all there, some with impressions only may not be.
"""
import argparse
import collections
import os
import re
import statistics
import subprocess
import sys
import urllib.parse

PROJECT_DIR = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..', '..'))
GOOGLE = os.path.join(PROJECT_DIR, '.claude', 'skills', 'tli-analytics', 'scripts', 'google.php')
BANDS = ((0, 3), (3, 6), (6, 10), (10, 1000))


def run(*command):
    done = subprocess.run(command, cwd=PROJECT_DIR, capture_output=True, text=True, timeout=600)
    if done.returncode != 0:
        sys.exit(done.stderr.strip() or f'{command[1]} exited with {done.returncode}')
    return done.stdout


def article_formats():
    out = run('php', 'bin/console', 'dbal:run-sql', 'SELECT id, format FROM article')
    return {int(m.group(1)): int(m.group(2)) for m in re.finditer(r'^\s*(\d+)\s+(\d+)\s*$', out, re.M)}


def kind_of(url, formats):
    """('guide'|'news'|'article?'|'forum'|'tag'|'home'|'other', key) for a page address."""
    path = urllib.parse.urlsplit(url).path
    if path in ('', '/'):
        return 'home', '/'
    if path.startswith('/forum'):
        topic = re.search(r'[?&]t=(\d+)', url)
        return 'forum', f'forum t={topic.group(1)}' if topic else path
    found = re.fullmatch(r'/[^/]+-\d+/[^/]*?-?(\d+)/?', path) or re.fullmatch(r'/(\d+)/?', path)
    if found:
        article = int(found.group(1))
        kind = {1: 'guide', 2: 'news'}.get(formats.get(article), 'article?')
        return kind, f'A{article}'
    if re.fullmatch(r'/[^/]+-\d+/?', path):
        return 'tag', path
    return 'other', path


def pages(window, args, formats):
    start, end = window.split(':')
    filters = [x for f in args.filter for x in ('--filter', f)]
    out = run('php', GOOGLE, 'gsc', '--dimensions', 'page', '--type', args.type, '--from', start, '--to', end,
              '--limit', '25000', *filters)
    grouped = collections.defaultdict(lambda: [0.0, 0.0, 0.0, ''])     # clicks, impressions, position x impressions
    for line in out.split('\n')[1:-2]:
        cells = line.split('\t')
        if len(cells) < 5:
            continue
        url, clicks, impressions, _, position = cells[:5]
        kind, key = kind_of(url, formats)
        if key.removeprefix('forum ') in args.without:
            continue
        row = grouped[(kind, key)]
        row[0] += float(clicks)
        row[1] += float(impressions)
        row[2] += (float(position) if position not in ('-', '') else 0) * float(impressions)
        row[3] = row[3] or url
    return grouped


def ctr(clicks, impressions):
    return clicks / impressions * 100 if impressions else 0.0


def change(new, old):
    return f'{(new / old - 1) * 100:+.0f}%' if old else '-'


def main():
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--before', required=True, help='YYYY-MM-DD:YYYY-MM-DD')
    parser.add_argument('--after', required=True, help='YYYY-MM-DD:YYYY-MM-DD')
    parser.add_argument('--type', default='web')
    parser.add_argument('--min-impressions', type=float, default=300)
    parser.add_argument('--top', type=int, default=15)
    parser.add_argument('--filter', action='append', default=[])
    parser.add_argument('--without', action='append', default=[], help='t=<topic> or A<article>, to leave it out')
    args = parser.parse_args()
    formats = article_formats()
    before, after = pages(args.before, args, formats), pages(args.after, args, formats)
    print(f'Search Console {args.type}, by page: {args.before} against {args.after}'
          + (f', filters: {", ".join(args.filter)}' if args.filter else '')
          + (f', without: {", ".join(args.without)}' if args.without else ''))

    print('\n== By kind of page (position: average weighted by impressions)')
    print(f'{"kind":<11} {"clicks before":>13} {"after":>9} {"change":>7}   {"impressions before":>18} {"after":>10}'
          f' {"change":>7}   {"CTR":>13}   {"position":>11}')
    together = {'guide+forum': ('guide', 'forum')}
    for kind in ('guide', 'news', 'forum', 'guide+forum', 'tag', 'home', 'article?', 'other', 'all'):
        rows_b = [v for (k, _), v in before.items() if kind == 'all' or k in together.get(kind, (kind,))]
        rows_a = [v for (k, _), v in after.items() if kind == 'all' or k in together.get(kind, (kind,))]
        cb, ib, pb = (sum(r[i] for r in rows_b) for i in range(3))
        ca, ia, pa = (sum(r[i] for r in rows_a) for i in range(3))
        if not (ib or ia):
            continue
        print(f'{kind:<11} {cb:>13,.0f} {ca:>9,.0f} {change(ca, cb):>7}   {ib:>18,.0f} {ia:>10,.0f} {change(ia, ib):>7}'
              f'   {ctr(cb, ib):5.2f}%>{ctr(ca, ia):5.2f}%   {pb / ib if ib else 0:4.1f} > {pa / ia if ia else 0:4.1f}')

    print(f'\n== CTR at the same position (pages with {args.min_impressions:g}+ impressions in both, position moved'
          ' by 0.5 or less)')
    for kind in ('guide', 'news', 'forum', 'all'):
        same = []
        for key, b in before.items():
            a = after.get(key)
            if (kind != 'all' and key[0] != kind) or not a or b[1] < args.min_impressions or a[1] < args.min_impressions:
                continue
            if abs(a[2] / a[1] - b[2] / b[1]) <= 0.5:
                same.append((b[2] / b[1], b, a))
        if not same:
            continue
        cb, ib = sum(s[1][0] for s in same), sum(s[1][1] for s in same)
        ca, ia = sum(s[2][0] for s in same), sum(s[2][1] for s in same)
        ratios = [ctr(s[2][0], s[2][1]) / ctr(s[1][0], s[1][1]) for s in same if s[1][0]]
        fell = sum(1 for s in same if ctr(s[2][0], s[2][1]) < ctr(s[1][0], s[1][1]))
        print(f'{kind:<6} {len(same):4d} pages: CTR {ctr(cb, ib):5.2f}% > {ctr(ca, ia):5.2f}% ({change(ctr(ca, ia), ctr(cb, ib))}),'
              f' fell on {fell}, median ratio {statistics.median(ratios) if ratios else 0:.2f}')
        for low, high in BANDS:
            band = [s for s in same if low <= s[0] < high]
            if band:
                cb, ib = sum(s[1][0] for s in band), sum(s[1][1] for s in band)
                ca, ia = sum(s[2][0] for s in band), sum(s[2][1] for s in band)
                print(f'         position {low:>2}-{high if high < 1000 else "":<3} {len(band):4d} pages: CTR {ctr(cb, ib):5.2f}%'
                      f' > {ctr(ca, ia):5.2f}% ({change(ctr(ca, ia), ctr(cb, ib))})')

    moves = []
    for key in set(before) | set(after):
        b, a = before.get(key, [0, 0, 0, '']), after.get(key, [0, 0, 0, ''])
        moves.append((a[0] - b[0], key, b, a))
    for title, chosen in (('lost', sorted(moves)[:args.top]), ('gained', sorted(moves, reverse=True)[:args.top])):
        print(f'\n== The {args.top} pages that {title} most clicks')
        for delta, (kind, key), b, a in chosen:
            if (title == 'lost' and delta >= 0) or (title == 'gained' and delta <= 0):
                continue
            position = (f'{b[2] / b[1]:.1f}' if b[1] else '-') + ' > ' + (f'{a[2] / a[1]:.1f}' if a[1] else '-')
            print(f'{delta:+7,.0f}  {kind:<8} {key:<14} clicks {b[0]:,.0f} > {a[0]:,.0f}, CTR {ctr(b[0], b[1]):.1f}%'
                  f' > {ctr(a[0], a[1]):.1f}%, position {position}  {(a[3] or b[3])[:90]}')


if __name__ == '__main__':
    main()
