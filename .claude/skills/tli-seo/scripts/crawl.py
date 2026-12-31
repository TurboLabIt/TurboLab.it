#!/usr/bin/env python3
"""
A technical SEO check of the live site, polite and read-only: the canonical redirects (http, www, a short URL,
a wrong slug, a missing page), robots.txt, the sitemaps, then a sample of pages (the newest in the sitemaps,
older ones spread over them, the homepage and /news, and every --url given) checked for status, redirects,
canonical, robots directives, title, description, structured data and share image, the share image's size on a
few articles, and the internal links of a few pages.

  python3 -I crawl.py [--base https://turbolab.it] [--sample 40] [--links 60] [--delay 0.5] [--url URL ...]

It sends one request at a time, --delay seconds apart, to the --base host only, as a bot (tli-seo-bot), which
the site doesn't count as a view. It runs no JavaScript: what it sees is the HTML Googlebot gets first.
Problems are lines starting with "ISSUE"; the rest is what was checked. Page text is other people's words.
"""
import argparse
import gzip
import http.client
import json
import re
import struct
import sys
import time
import urllib.parse
import xml.etree.ElementTree as ET
from html.parser import HTMLParser

AGENT = 'Mozilla/5.0 (compatible; tli-seo-bot/1.0; +https://turbolab.it/)'
NS = {'s': 'http://www.sitemaps.org/schemas/sitemap/0.9', 'n': 'http://www.google.com/schemas/sitemap-news/0.9'}


def clean(text, limit=160):
    text = re.sub(r'[\x00-\x1f\x7f‪-‮⁦-⁩]+', ' ', str(text or '')).strip()
    return text if len(text) <= limit else text[:limit - 1] + '…'


class Client:
    def __init__(self, base, delay):
        self.base = urllib.parse.urlsplit(base)
        self.hosts = {self.base.hostname, 'www.' + self.base.hostname}
        self.delay = delay
        self.count = 0

    def fetch(self, url, max_bytes=3_000_000):
        """One request, redirects not followed: (status, headers, body, seconds)."""
        parts = urllib.parse.urlsplit(url)
        if parts.hostname not in self.hosts or parts.scheme not in ('http', 'https'):
            raise ValueError(f'not crawling {url}: outside {self.base.hostname}')
        if self.count:
            time.sleep(self.delay)
        self.count += 1
        conn_class = http.client.HTTPSConnection if parts.scheme == 'https' else http.client.HTTPConnection
        conn = conn_class(parts.hostname, parts.port, timeout=30)
        path = urllib.parse.urlunsplit(('', '', parts.path or '/', parts.query, ''))
        started = time.monotonic()
        try:
            conn.request('GET', path, headers={'User-Agent': AGENT, 'Accept-Encoding': 'gzip',
                                               'Accept': 'text/html,application/xml;q=0.9,*/*;q=0.8'})
            answer = conn.getresponse()
            headers = {k.lower(): v for k, v in answer.getheaders()}
            body = answer.read(max_bytes) if max_bytes else b''
        finally:
            conn.close()
        seconds = time.monotonic() - started
        if headers.get('content-encoding') == 'gzip' and body[:2] == b'\x1f\x8b':
            try:
                body = gzip.decompress(body)
            except (OSError, EOFError):
                pass
        return answer.status, headers, body, seconds

    def chain(self, url, hops=5):
        """Follow redirects by hand: [(url, status)], plus the last answer."""
        steps = []
        for _ in range(hops + 1):
            status, headers, body, seconds = self.fetch(url)
            steps.append((url, status))
            if status in (301, 302, 303, 307, 308) and headers.get('location'):
                url = urllib.parse.urljoin(url, headers['location'])
                if urllib.parse.urlsplit(url).hostname not in self.hosts:
                    steps.append((url, 'external'))
                    return steps, (status, headers, b'', seconds)
                continue
            return steps, (status, headers, body, seconds)
        return steps, (status, headers, body, seconds)


class Page(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.title, self.in_title, self.meta, self.canonical, self.lang = '', False, {}, [], ''
        self.jsonld, self.in_jsonld, self.h1, self.links = [], False, 0, []

    def handle_starttag(self, tag, attrs):
        a = {k.lower(): (v or '') for k, v in attrs}
        if tag == 'html':
            self.lang = a.get('lang', '')
        elif tag == 'title':
            self.in_title = True
        elif tag == 'meta':
            key = (a.get('name') or a.get('property') or '').lower()
            if key:
                self.meta.setdefault(key, []).append(a.get('content', ''))
        elif tag == 'link' and 'canonical' in a.get('rel', '').lower().split():
            self.canonical.append(a.get('href', ''))
        elif tag == 'script' and a.get('type', '').lower() == 'application/ld+json':
            self.in_jsonld = True
            self.jsonld.append('')
        elif tag == 'h1':
            self.h1 += 1
        elif tag == 'a' and a.get('href'):
            self.links.append(a['href'])

    def handle_endtag(self, tag):
        if tag == 'title':
            self.in_title = False
        elif tag == 'script':
            self.in_jsonld = False

    def handle_data(self, data):
        if self.in_title:
            self.title += data
        if self.in_jsonld:
            self.jsonld[-1] += data


def norm(url):
    parts = urllib.parse.urlsplit(url)
    return urllib.parse.urlunsplit((parts.scheme, (parts.netloc or '').lower(), parts.path or '/', parts.query, ''))


def parse_xml(data):
    """ElementTree, but never on a document with a DTD: no entity can expand (billion laughs) or be fetched (XXE)."""
    if re.search(rb'<!(DOCTYPE|ENTITY)', data, re.IGNORECASE):
        raise ValueError('the document declares a DTD or an entity: not parsed')
    return ET.fromstring(data)


def image_size(data):
    """(width, height) of a PNG, GIF, JPEG, WebP or AVIF, from its first bytes; None if unknown."""
    if data[:8] == b'\x89PNG\r\n\x1a\n':
        return struct.unpack('>II', data[16:24])
    if data[:6] in (b'GIF87a', b'GIF89a'):
        return struct.unpack('<HH', data[6:10])
    if data[:4] == b'RIFF' and data[8:12] == b'WEBP':
        chunk = data[12:16]
        if chunk == b'VP8X':
            return (int.from_bytes(data[24:27], 'little') + 1, int.from_bytes(data[27:30], 'little') + 1)
        if chunk == b'VP8L':
            bits = int.from_bytes(data[21:25], 'little')
            return ((bits & 0x3FFF) + 1, ((bits >> 14) & 0x3FFF) + 1)
        if chunk == b'VP8 ':
            return (struct.unpack('<H', data[26:28])[0] & 0x3FFF, struct.unpack('<H', data[28:30])[0] & 0x3FFF)
    if data[:2] == b'\xff\xd8':
        i = 2
        while i + 9 < len(data):
            if data[i] != 0xFF:
                i += 1
                continue
            marker = data[i + 1]
            if marker in (0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF):
                height, width = struct.unpack('>HH', data[i + 5:i + 9])
                return width, height
            if marker in (0xD8, 0x01) or 0xD0 <= marker <= 0xD7:
                i += 2
                continue
            i += 2 + struct.unpack('>H', data[i + 2:i + 4])[0]
    found = data.find(b'ispe')
    if found > 0 and data[4:8] == b'ftyp':
        return struct.unpack('>II', data[found + 8:found + 16])
    return None


def jsonld_types(blocks):
    """[(types, object, error)] for each JSON-LD block, @graph unrolled."""
    out = []
    for block in blocks:
        try:
            data = json.loads(block)
        except ValueError as error:
            out.append(([], None, f'invalid JSON: {error}'))
            continue
        items = data if isinstance(data, list) else data.get('@graph', [data]) if isinstance(data, dict) else []
        for item in items:
            if isinstance(item, dict):
                kind = item.get('@type', [])
                out.append((kind if isinstance(kind, list) else [kind], item, None))
    return out


def main():
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--base', default='https://turbolab.it')
    parser.add_argument('--sample', type=int, default=40)
    parser.add_argument('--links', type=int, default=60)
    parser.add_argument('--delay', type=float, default=0.5)
    parser.add_argument('--url', action='append', default=[], help='a page to check too (repeatable)')
    args = parser.parse_args()
    base = args.base.rstrip('/')
    host = urllib.parse.urlsplit(base).hostname
    client = Client(base, args.delay)
    issues = 0

    def issue(text):
        nonlocal issues
        issues += 1
        print(f'ISSUE {text}')

    # 1. how the site's addresses converge on one canonical form
    print('== Canonical redirects')
    probes = [
        (f'http://{host}/', f'{base}/', 'http to https'),
        (f'https://www.{host}/', f'{base}/', 'www to the bare host'),
        (f'{base}/1939', None, 'a short article URL'),
        (f'{base}/windows-10/wrong-slug-1939', None, 'an article URL with a wrong slug'),
        (f'{base}/tli-seo-no-such-page-{int(time.time())}', None, 'a page that does not exist'),
    ]
    for url, expected, label in probes:
        try:
            steps, (status, _, _, _) = client.chain(url)
        except Exception as error:
            issue(f'{label}: {url} failed: {clean(error)}')
            continue
        route = ' -> '.join(f'{u} [{s}]' for u, s in steps)
        if label == 'a page that does not exist':
            print(f'{label}: {route}')
            if status != 404:
                issue(f'{label} answers {status}, not 404 (a soft 404 wastes crawl and can be indexed)')
            continue
        print(f'{label}: {route}')
        if steps[0][1] != 301:
            issue(f'{label}: first answer {steps[0][1]}, not a 301')
        if len(steps) > 2:
            issue(f'{label}: {len(steps) - 1} redirects in a row, not one')
        if expected and steps[-1][0] != expected:
            issue(f'{label}: ends at {steps[-1][0]}, not {expected}')
        if status != 200:
            issue(f'{label}: ends with {status}')

    # 2. robots.txt and the sitemaps it names
    print('\n== robots.txt')
    status, _, body, _ = client.fetch(f'{base}/robots.txt')
    robots = body.decode('utf-8', 'replace')
    if status != 200:
        issue(f'robots.txt answers {status}')
    for line in robots.splitlines():
        if line.strip() and not line.startswith('#'):
            print(f'  {clean(line, 200)}')
    sitemaps = re.findall(r'(?im)^\s*sitemap:\s*(\S+)', robots)
    if f'{base}/sitemap/news.xml' not in sitemaps:
        sitemaps.append(f'{base}/sitemap/news.xml')

    print('\n== Sitemaps')
    urls, news, seen_maps = {}, [], set()
    queue = list(sitemaps)
    while queue and len(seen_maps) < 40:
        sitemap = queue.pop(0)
        if sitemap in seen_maps:
            continue
        seen_maps.add(sitemap)
        try:
            status, _, body, _ = client.fetch(sitemap, max_bytes=60_000_000)
            if body[:2] == b'\x1f\x8b':
                body = gzip.decompress(body)
            root = parse_xml(body)
        except Exception as error:
            issue(f'sitemap {sitemap} could not be read: {clean(error)}')
            continue
        if status != 200:
            issue(f'sitemap {sitemap} answers {status}')
        if root.tag.endswith('sitemapindex'):
            children = [loc.text.strip() for loc in root.findall('s:sitemap/s:loc', NS) if loc.text]
            print(f'{sitemap}: index of {len(children)} sitemap(s)')
            queue.extend(children)
            continue
        entries = root.findall('s:url', NS)
        lastmods, fragments, foreign = [], [], []
        for entry in entries:
            loc = (entry.findtext('s:loc', '', NS) or '').strip()
            lastmod = (entry.findtext('s:lastmod', '', NS) or '').strip()
            published = (entry.findtext('n:news/n:publication_date', '', NS) or '').strip()
            if loc:
                urls.setdefault(norm(loc), lastmod or published)
                lastmods.append(lastmod or published)
                if published:
                    news.append((published, loc))
                parts = urllib.parse.urlsplit(loc)
                if parts.fragment:
                    fragments.append(loc)
                if parts.scheme != 'https' or parts.hostname != host:
                    foreign.append(loc)
        dated = sorted(x for x in lastmods if x)
        print(f'{sitemap}: {len(entries)} URL(s)' + (f', dates {dated[0][:10]} to {dated[-1][:10]}' if dated else ''))
        if fragments:
            issue(f'{sitemap}: {len(fragments)} URL(s) with a #fragment (e.g. {clean(fragments[0])}):'
                  ' a sitemap lists pages, and Google drops the fragment')
        if foreign:
            issue(f'{sitemap}: {len(foreign)} URL(s) not on https://{host} (e.g. {clean(foreign[0])})')
    if news:
        newest = max(news)[0]
        print(f'news sitemap: {len(news)} news, newest published {newest}')
    else:
        print('news sitemap: no news in it (fine only if nothing was published in the last two days)')

    # 3. the sample: mostly the site's own pages, a few forum ones (phpBB's templates, checked as a group)
    def is_forum(url):
        return urllib.parse.urlsplit(url).path.startswith('/forum')

    listed = sorted(urls.items(), key=lambda kv: kv[1], reverse=True)
    site = [u for u, _ in listed if not is_forum(u)]
    forum = [u for u, _ in listed if is_forum(u)]
    room = max(0, args.sample - 2 - len(args.url) - 4)
    spread = site[8:][::max(1, len(site[8:]) // max(1, room - 8))][:max(0, room - 8)]
    picked = [f'{base}/', f'{base}/news', *args.url, *site[:8], *spread, *forum[:2], *forum[2:][::max(1, len(forum) // 2)][:2]]
    sample = list(dict.fromkeys(norm(u) for u in picked))
    print(f'\n== {len(sample)} pages ({len(site)} site URLs and {len(forum)} forum URLs in the sitemaps)')
    titles, descriptions, checked, article_pages, internal = {}, {}, set(), [], {}
    forum_notes, forum_count, analyzed = {}, 0, set()
    for url in sample:
        try:
            steps, (status, headers, body, seconds) = client.chain(url)
        except Exception as error:
            issue(f'{clean(url)}: {clean(error)}')
            continue
        final = norm(steps[-1][0])
        checked.update(norm(u) for u, _ in steps)
        in_sitemap = url in urls
        if len(steps) > 1:
            label = 'listed in a sitemap, but redirects' if in_sitemap else 'redirects'
            (issue if in_sitemap else print)(f'{clean(url)}: {label}: ' + ' -> '.join(f'{u} [{s}]' for u, s in steps[1:]))
        if status != 200:
            issue(f'{clean(url)}: ends with {status}')
            continue
        if final in analyzed:       # a short URL given with --url that leads to a page already in the sample
            continue
        analyzed.add(final)
        page = Page()
        page.feed(body.decode('utf-8', 'replace'))
        found = []          # this page's problems
        robots_meta = ','.join(page.meta.get('robots', [])).lower()
        x_robots = headers.get('x-robots-tag', '').lower()
        if 'noindex' in robots_meta or 'noindex' in x_robots:
            if in_sitemap:
                found.append('noindex, though listed in a sitemap')
            else:
                print(f'{clean(final)}: noindex')
        elif 'max-image-preview:large' not in robots_meta:
            found.append('no max-image-preview:large in the robots meta')
        if len(page.canonical) != 1:
            found.append(f'{len(page.canonical)} canonical links')
        elif norm(urllib.parse.urljoin(final, page.canonical[0])) != final:
            found.append(f'canonical points elsewhere ({clean(page.canonical[0], 90)})')
        title = clean(page.title, 400)
        description = clean((page.meta.get('description') or [''])[0], 400)
        if not title:
            found.append('no title')
        titles.setdefault(title, []).append(final)
        if not description:
            found.append('no meta description')
        else:
            descriptions.setdefault(description, []).append(final)
        if page.h1 != 1:
            found.append(f'{page.h1} h1 elements')
        og_image = (page.meta.get('og:image') or [''])[0]
        if not og_image.startswith('https://'):
            found.append('no absolute og:image')
        kinds = []
        published = (page.meta.get('article:published_time') or [''])[0]
        scheduled = False
        for types, item, error in jsonld_types(page.jsonld):
            if error:
                found.append(f'JSON-LD {error}')
                continue
            kinds.extend(types)
            if {'Article', 'NewsArticle', 'BlogPosting'} & set(types):
                missing = [f for f in ('headline', 'image', 'datePublished', 'dateModified', 'author', 'publisher') if not item.get(f)]
                # a scheduled article is live before its date and by design says it nowhere: both are missing, or it's a bug
                if 'datePublished' in missing and not published:
                    scheduled = True
                    missing.remove('datePublished')
                if missing:
                    found.append(f'{"/".join(types)} without {", ".join(missing)}')
                article_pages.append((final, og_image))
        og_type = (page.meta.get('og:type') or [''])[0]
        if og_type == 'article' and not is_forum(final) and not {'Article', 'NewsArticle', 'BlogPosting'} & set(kinds):
            found.append('an article page without Article/NewsArticle JSON-LD'
                         + (f' (article:published_time {clean(published, 40)})' if published else ''))
        if seconds > 2:
            found.append(f'{seconds:.1f}s to answer')
        if is_forum(final):
            forum_count += 1
            for problem in found:
                forum_notes.setdefault(re.sub(r' \(.*', '', problem), []).append(final)
        else:
            for problem in found:
                issue(f'{clean(final)}: {problem}')
        print(f'{clean(final, 110)}: {status}, {seconds:.1f}s, {len(body) // 1024} KB, '
              f'JSON-LD {"/".join(kinds) if kinds else "none"}, title {len(title)} chars'
              + (', scheduled (no date yet)' if scheduled else ''))
        if final == norm(f'{base}/') or (article_pages and article_pages[-1][0] == final and len(article_pages) <= 3):
            for href in page.links:
                link = urllib.parse.urljoin(final, href)
                if urllib.parse.urlsplit(link).scheme in ('http', 'https') \
                        and urllib.parse.urlsplit(link).hostname in client.hosts:
                    internal.setdefault(norm(link), final)
    for problem, pages in forum_notes.items():
        issue(f'forum (phpBB): {problem} on {len(pages)} of {forum_count} forum page(s), e.g. {clean(pages[0], 90)}')
    for title, pages in titles.items():
        if title and len(pages) > 1:
            issue(f'the same title on {len(pages)} pages: {clean(title, 100)}')
    for description, pages in descriptions.items():
        if len(pages) > 1:
            issue(f'the same description on {len(pages)} pages: {clean(description, 100)}')

    # 4. the share image of a few articles: Discover wants it at least 1200 px wide
    print('\n== Share images (og:image) of articles')
    for final, og_image in article_pages[:6]:
        try:
            status, headers, body, _ = client.fetch(og_image, max_bytes=262_144)
            size = image_size(body)
        except Exception as error:
            issue(f'{clean(og_image)}: {clean(error)}')
            continue
        print(f'{clean(og_image, 110)}: {status}, {headers.get("content-type", "?")}, {size[0]}x{size[1]}' if size
              else f'{clean(og_image, 110)}: {status}, {headers.get("content-type", "?")}, size not readable')
        if status != 200:
            issue(f'share image of {clean(final)} answers {status}')
        elif size and size[0] < 1200:
            issue(f'share image of {clean(final)} is {size[0]} px wide: Discover wants 1200 or more')

    # 5. internal links of the homepage and of the first articles: each should answer 200 at once
    todo = [link for link in internal if link not in checked][:args.links]
    print(f'\n== Internal links: {len(todo)} of {len(internal)} found on the homepage and {min(3, len(article_pages))}'
          ' article(s), not already checked above')
    outcome = {}
    for link in todo:
        try:
            status, headers, _, _ = client.fetch(link, max_bytes=0)
        except Exception as error:
            status, headers = f'error {clean(error, 60)}', {}
        outcome.setdefault(status, []).append((link, headers.get('location', '')))
    for status in sorted(outcome, key=str):
        print(f'{status}: {len(outcome[status])}')
        if status != 200:
            for link, location in outcome[status][:5]:
                target = f' -> {urllib.parse.urljoin(link, location)}' if location else ''
                line = f'{clean(link, 120)}{target} (linked from {clean(internal[link], 90)})'
                (print if status in (301, 302, 307, 308) and '/forum/' in link else issue)(f'  {status} {line}')
    print(f'\n{client.count} requests, {issues} issue(s)')


if __name__ == '__main__':
    sys.exit(main())
