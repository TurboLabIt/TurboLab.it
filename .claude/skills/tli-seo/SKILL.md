---
name: tli-seo
description: >-
  A full analysis of how TurboLab.it's traffic is doing and why, fanned out to parallel agents: Google Search's
  trend, Discover and Google News, all the traffic in Analytics, the articles, the live site's technical side, our
  own changes and Google's; then two skeptics try to refute what they found, and the report ranks the problems and
  proposes corrective actions. Use this skill whenever the question is the site's traffic or SEO as a whole, or a
  change in it: "how's the traffic going", "why did traffic drop", "SEO audit", "analisi SEO", "come va il
  traffico", "what should we fix for Google", after a Google core update, for a monthly review, or for a traffic
  check that CLAUDE.md or memory schedules. For one figure (an article's views, one query) tli-analytics is enough.
---

# Traffic and SEO analysis

A traffic question on this site is rarely answered by one report. On 2026-12-05 one afternoon found a quarter of
Google's clicks lost from mid-November, which only the days could date and tie to the November core update (October's
total was swollen by one viral news), a Discover "collapse" that was only a month without a spike, Analytics recording
no clicks and no scrolls, and two dev hosts sending their visits to the production property. Each came from a
different angle, and two were the opposite of what the first numbers said. So this skill looks from seven angles at
once, each an agent with its own data, and then has two skeptics try to break every finding before anything is
proposed.

## Before the run

1. **Data access.** `php .claude/skills/tli-analytics/scripts/google.php gsc --limit 1` must answer. If it says
   "no service-account key", stop: that skill says the key is the user's to provide.
2. **The context.** `python3 -I .claude/skills/tli-seo/scripts/context.py` prints the data ranges, Google's ranking
   and serving incidents (Search Status Dashboard) with their state, the Search blog posts in the range, and the
   previous report. Keep its output: it goes to every agent. A pre-announced update is listed from the day of the
   announcement, so the state matters: the first run blamed one that hadn't been released.
3. **The question.** If the user asked something specific ("why did Discover drop in November?"), it becomes the
   run's focus: every lens answers it from its angle, besides its own work.

## The run

```
Workflow({ scriptPath: '/var/www/turbolab.it/.claude/skills/tli-seo/workflow.js',
           args: { today: '<YYYY-MM-DD>', context: '<context.py output, verbatim>', focus: '<the question, or omit>' } })
```

The script holds every agent's brief, the lessons they all get, and the shape of what they return. Seven lenses run
first, two at a time (the harness's limit), then the two skeptics. It is expensive: the first run (2026-12-05, at max
effort) took two hours, 924 tool calls and 2.9 million tokens. Say so before starting it unless the user asked for
the run, start it in the background, and wait for the notification. The agents inherit the session's effort.

| Lens | Looks at |
|---|---|
| `search-trend` | Google Search clicks: trend, level shifts and their dates, impressions against CTR, device, country, the pages and sections that moved, brand queries |
| `discover-news` | Discover, Google News, the News tab: spikes and the articles picked up, news output per week, the newest news's markup and images, scheduled articles indexed early |
| `audience` | Analytics: which totals can be trusted (hosts, bot floods, events), channels and sources by month, organic sessions against Search Console, social, engagement |
| `content` | Articles: top pages, decay, striking-distance queries, low CTR for the position, cannibalization, stale content, the 10 updates that would pay most |
| `technical` | The live site: `crawl.py`, Search Console's sitemaps and URL inspection, structured data, canonicals, redirects, and where in the code each problem comes from |
| `site-changes` | Our commits over the range on what Google sees, lined up with the level shifts, each suspect checked on the live site |
| `google-changes` | Google's updates and product changes over the range, whether they reach Italy, what in our data matches them, what the site can do |

Then the findings that aren't low-severity or healthy go to two skeptics together: one re-runs the numbers, the other
pits each cause against its rivals. Each finding gets a verdict: confirmed, corrected, refuted or uncertain.

## The report

1. **Read the result**: each lens's summary, metrics, findings and unchecked items, then the two lists of verdicts.
   Drop what is refuted; take the corrected numbers; a cause marked uncertain is written as uncertain, with what would
   settle it. If a lens came back empty, say so: that angle wasn't covered.
2. **Recorded decisions win over findings.** CLAUDE.md, the memory notes and the docs ("scelta voluta") record what Zane
   decided and asked not to reopen: no campaign tags on links, the "(aggiornato: …)" title suffix, the weekly newsletter
   (no daily digest, no breaking news by e-mail: the fast channels are RSS, Telegram and the social pages), the ad
   placements, no SRI on the CDN tag, a published article indexed at once whatever its date (the date only staggers the
   homepage and social), Search Console's "Redirect error" on the Downloads that point to a `magnet:` or `ed2k:` link
   (`docs/downloadable-files.md`), the accepted residues. The articles' side column already lists the latest articles:
   "show the news on the guides" isn't missing. A proposal that contradicts one goes under "Already decided", with the decision it
   meets, not among the actions. A risk he chose to keep for now goes under "Accepted risks" instead, measured again
   with this run's data: the report reminds him of it every time, and the run never closes it on its own.
3. **The previous report**, if the context names one: what moved since, which of its actions were done (git log, the
   live site) and what they did.
4. **Write it** in the conversation's language (Zane writes in Italian), with these parts:
   - *In short*: how the traffic is doing and why, in a few sentences.
   - *The numbers*: Search clicks, Discover, Google News, Analytics sessions by channel, each against the period
     before and the year before, with the reliable periods only.
   - *Problems*, ranked by what they cost: evidence, cause and how sure, the skeptics' verdict.
   - *Actions*, ranked by gain for effort: who (code, editorial, Zane), effort, expected effect, how to measure it.
   - *Accepted risks*: each with what it costs today, what it would cost if Google acted, and the signal to watch.
   - *Already decided*, *to check next time*, *not covered*.
5. **Save it** as `.claude/seo-reports/<YYYY-MM-DD>.md`, with the workflow's raw result as `<YYYY-MM-DD>.json` beside
   it: the next run compares against them. The folder is local (`.gitignore` keeps `.claude/` out, but for the skills
   and the shared settings): it lists the site's weak spots along with the figures, and that stays off GitHub.
6. **In the reply**: the short version and the first actions, with the report's path. Offer to carry out the code
   actions (each a normal change, tested and committed) or to open issues (the `tli-issue` skill). The run itself
   changes nothing.

## The scripts

They answer in a few seconds, so they serve follow-up questions too, without a new run.

- `scripts/trend.py` reads one daily series from Search Console (`gsc --type web|discover|googleNews|news`) or
  Analytics (`ga4 --metric sessions`), with the tli-analytics filters: months year on year, the last 26 weeks, level
  shifts (a typical week before a day against one after it, per-weekday medians, so the weekly cycle and one-day
  spikes don't count), spikes (`--spike-pages` names the pages, or Analytics's source and landing page) and the last
  28 days against the 28 before and the year before. Its docstring explains the method and its limits.
- `scripts/compare.py` sets Search Console's pages over two periods side by side, by kind (guide, news, forum topic,
  tag page; each article once by its ID, whatever addresses its title gave it): clicks, impressions, CTR and
  position by kind, the CTR at the same position (pages whose position moved by 0.5 or less, by position band: the
  measure of AI answers taking the click) and the pages that lost and gained most. Three lenses of the first run
  each wrote it for themselves.
- `scripts/crawl.py` checks the live site over HTTPS: the canonical redirects (http, www, a short URL, a wrong slug,
  a missing page), robots.txt, every sitemap, a sample of pages (canonical, robots meta, title, description,
  JSON-LD, og:image, h1) with forum pages summed up as a group, the share image's size, and the internal links of
  the homepage and a few articles. One request at a time (`--delay`), the `--base` host only, as `tli-seo-bot`,
  which the site's view counter skips (`CrawlerDetect`). It runs no JavaScript: it sees the HTML Google gets first.
  Lines starting with `ISSUE` are the problems.
- `scripts/context.py` builds the context above.
- `google.php sitemaps` and `google.php inspect <url>…` (tli-analytics) read Search Console's sitemaps and its URL
  inspection: coverage, last crawl, Google's canonical against ours, rich-result errors. Inspection allows 2,000
  addresses a day.

## What it doesn't do

- **Production's server logs** (what Googlebot requested, its errors) need SSH to production, which is read-only and
  Zane's to allow, case by case: no agent uses it. If the findings point there, ask him.
- **Core Web Vitals**: not measured here. The `tli-lighthouse` skill measures them; Search Console's field data isn't
  in its API.
- **Competitors**: no data on them.
- **Changes**: it proposes. Fixes follow the usual path (a tested change and `tli-commit`, or `tli-issue`), and
  anything in Search Console, Analytics or a Google profile is Zane's.
