#!/usr/bin/env python3
"""
A daily series from Search Console or Google Analytics, read for what month totals hide: the months and the
weeks with their change over the year before, the level shifts (a drop or a rise that lasts), the one-day spikes
and the last 28 days against the 28 before and the same days a year earlier.

  python3 -I trend.py gsc [--type web|discover|googleNews|news] [--from YYYY-MM-DD] [--to YYYY-MM-DD]
                          [--filter 'page=@/news/' ...] [--spike-pages]
  python3 -I trend.py ga4 [--metric sessions] [--from YYYY-MM-DD] [--to YYYY-MM-DD]
                          [--filter 'hostName==turbolab.it' ...] [--spike-pages]

Defaults: Search Console from 480 days ago (it keeps 16 months) to 3 days ago (it lags), Analytics from 480 days
ago to yesterday. Filters are the tli-analytics ones. It reads through that skill's google.php, read-only.

How a level shift is found: for each day, a typical week before it (per weekday, the median of the 4 weeks
before) is set against a typical week from it on (the median of up to 4 weeks after, at least 2). Medians per
weekday cancel the weekly cycle and ignore a one-day spike. The largest changes over the threshold, at least
3 weeks apart, are listed. A shift with less than 4 weeks after it is marked: it is still settling. With windows
of 4 weeks the day of a shift is approximate, and so is the run of days over the threshold around it: the weeks
table, or the daily rows (google.php gsc --dimensions date), date it to the day.
"""
import argparse
import datetime as dt
import os
import statistics
import subprocess
import sys

PROJECT_DIR = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..', '..'))
GOOGLE = os.path.join(PROJECT_DIR, '.claude', 'skills', 'tli-analytics', 'scripts', 'google.php')
DAY = dt.timedelta(days=1)


def google(*args):
    run = subprocess.run(['php', GOOGLE, *args], cwd=PROJECT_DIR, capture_output=True, text=True, timeout=300)
    if run.returncode != 0:
        sys.exit(run.stderr.strip() or f'google.php exited with {run.returncode}')
    lines = run.stdout.rstrip('\n').split('\n')
    # header, rows, then the "N row(s) ..." line
    return lines[0].split('\t'), [line.split('\t') for line in lines[1:-1]]


def load(args):
    """{date: (value, impressions or None)}, every day of the range present (0 when Google has no row)."""
    filters = [x for f in args.filter for x in ('--filter', f)]
    # a row a day, the oldest first: a limit below the range's days would drop the latest ones, and say nothing
    limit = str((args.end - args.start).days + 1)
    if args.source == 'gsc':
        _, rows = google('gsc', '--dimensions', 'date', '--type', args.type, '--from', args.start.isoformat(),
                         '--to', args.end.isoformat(), '--limit', limit, *filters)
        found = {dt.date.fromisoformat(r[0]): (float(r[1]), float(r[2])) for r in rows}
    else:
        _, rows = google('ga4', '--dimensions', 'date', '--metrics', args.metric, '--from', args.start.isoformat(),
                         '--to', args.end.isoformat(), '--limit', limit, *filters)
        found = {dt.datetime.strptime(r[0], '%Y%m%d').date(): (float(r[1]), None) for r in rows}
    if not found:
        sys.exit('no data for that range and those filters')
    first, last = min(found), max(found)
    span = (last - first).days + 1
    # a dense series (web search, sessions) has a row every day: a missing day at the end is "not in yet", not 0
    end = last if len(found) > 0.9 * span else args.end
    series, day = {}, args.start
    while day <= end:
        series[day] = found.get(day, (0.0, 0.0 if args.source == 'gsc' else None))
        day += DAY
    return series


def pct(new, old):
    if not old:
        return '    -'
    return f'{(new / old - 1) * 100:+5.0f}%'


def ctr(clicks, impressions):
    return f'{clicks / impressions * 100:4.1f}%' if impressions else '   - '


def number(value):
    return f'{value:,.0f}'.replace(',', '.')


def window(series, start, days):
    return [series[start + i * DAY] for i in range(days) if start + i * DAY in series]


def totals(points):
    return sum(p[0] for p in points), sum(p[1] or 0 for p in points)


def typical_week(series, start, weeks):
    """Sum over the 7 weekdays of the median of that weekday in the given weeks."""
    level = 0.0
    for weekday in range(7):
        values = [series[start + (w * 7 + weekday) * DAY][0] for w in range(weeks)
                  if start + (w * 7 + weekday) * DAY in series]
        level += statistics.median(values) if values else 0.0
    return level


def year_before(day):
    try:
        return day.replace(year=day.year - 1)
    except ValueError:      # 29 February
        return day.replace(year=day.year - 1, day=28)


def months_table(series, is_gsc):
    months = {}
    for day, (value, impressions) in series.items():
        key = (day.year, day.month)
        m = months.setdefault(key, [0.0, 0.0, 0, 0.0, 0.0, True])
        m[0] += value
        m[1] += impressions or 0
        m[2] += 1
        earlier = series.get(year_before(day))
        if earlier is None:
            m[5] = False    # some day of this month has no day a year before in the range
        else:
            m[3] += earlier[0]
            m[4] += earlier[1] or 0
    print('\n== Months (* = incomplete month in the range; YoY = against the same days a year before)')
    print('month      value' + ('   impressions    ctr' if is_gsc else '') + '   YoY value' + ('   YoY impr.' if is_gsc else ''))
    for (year, month), (value, impressions, days, value_before, impr_before, comparable) in sorted(months.items()):
        full = days == (dt.date(year + (month == 12), month % 12 + 1, 1) - dt.date(year, month, 1)).days
        line = f'{year}-{month:02d}{" " if full else "*"}  {number(value):>9}'
        if is_gsc:
            line += f'   {number(impressions):>11}  {ctr(value, impressions)}'
        line += f'   {pct(value, value_before) if comparable else "    -":>9}'
        if is_gsc:
            line += f'   {pct(impressions, impr_before) if comparable else "    -":>10}'
        print(line)


def weeks_table(series, is_gsc, count=26):
    last = max(series)
    sunday = last - dt.timedelta(days=(last.weekday() + 1) % 7)   # the last complete Monday-Sunday week
    print(f'\n== Last {count} complete weeks (Monday to Sunday; vs 52w = the same week 364 days before)')
    print('week of       value' + ('   impressions    ctr' if is_gsc else '') + '   vs prev.   vs 52w')
    rows = []
    for back in range(count - 1, -1, -1):
        monday = sunday - dt.timedelta(days=6 + 7 * back)
        if monday < min(series):
            continue
        value, impressions = totals(window(series, monday, 7))
        previous = totals(window(series, monday - 7 * DAY, 7))[0] if monday - 7 * DAY >= min(series) else None
        year_ago = totals(window(series, monday - 364 * DAY, 7))[0] if monday - 364 * DAY >= min(series) else None
        rows.append(f'{monday.isoformat()}  {number(value):>9}'
                    + (f'   {number(impressions):>11}  {ctr(value, impressions)}' if is_gsc else '')
                    + f'   {pct(value, previous) if previous is not None else "    -":>8}'
                    + f'   {pct(value, year_ago) if year_ago is not None else "    -":>6}')
    print('\n'.join(rows))


def level_shifts(series, is_gsc, threshold, min_level):
    days = sorted(series)
    first, last = days[0], days[-1]
    candidates, ratios = [], {}
    for day in days:
        if day - 28 * DAY < first:
            continue
        after_days = ((last - day).days + 1) // 7 * 7
        weeks_after = min(4, after_days // 7)
        if weeks_after < 2:
            continue
        before = typical_week(series, day - 28 * DAY, 4)
        after = typical_week(series, day, weeks_after)
        if before < min_level:
            continue
        ratio = after / before
        ratios[day] = ratio
        if abs(ratio - 1) >= threshold:
            candidates.append((abs(ratio - 1), day, ratio, before, after, weeks_after))
    chosen = []
    for score, day, ratio, before, after, weeks_after in sorted(candidates, reverse=True):
        if all(abs((day - c[0]).days) >= 21 for c in chosen):
            chosen.append((day, ratio, before, after, weeks_after))
    print(f'\n== Level shifts (a typical week before against one after; threshold {threshold * 100:.0f}%,'
          f' typical week before at least {number(min_level)})')
    if not chosen:
        print('none: no lasting change over the threshold')
        return
    def over(day, sign):
        ratio = ratios.get(day)
        return ratio is not None and (ratio - 1) * sign >= threshold

    for day, ratio, before, after, weeks_after in sorted(chosen):
        sign = 1 if ratio > 1 else -1
        start = end = day
        while over(start - DAY, sign):
            start -= DAY
        while over(end + DAY, sign):
            end += DAY
        line = (f'{day.isoformat()} ({day.strftime("%a")}): {pct(after, before).strip()}, typical week'
                f' {number(before)} -> {number(after)}; over the threshold from {start.isoformat()} to {end.isoformat()}')
        if is_gsc:
            b_clicks, b_impr = totals(window(series, day - 28 * DAY, 28))
            a_clicks, a_impr = totals(window(series, day, weeks_after * 7))
            line += (f'; impressions per day {number(b_impr / 28)} -> {number(a_impr / (weeks_after * 7))}'
                     f' ({pct(a_impr / (weeks_after * 7), b_impr / 28).strip()}), CTR {ctr(b_clicks, b_impr).strip()}'
                     f' -> {ctr(a_clicks, a_impr).strip()}')
        if weeks_after < 4:
            line += f'  [only {weeks_after} weeks after it: still settling]'
        print(line)
    if is_gsc:
        print('Impressions moving with the clicks and a steady CTR: visibility changed (rankings, coverage).'
              ' A CTR change with steady impressions: the snippet, the SERP layout or the AI features.')


def spikes(series, args):
    days = sorted(series)
    found = []
    for day in days:
        if day - 28 * DAY < days[0]:
            continue
        baseline = statistics.median(p[0] for p in window(series, day - 28 * DAY, 28))
        value = series[day][0]
        if value >= max(3 * baseline, baseline + args.spike_min):
            found.append((day, value, baseline))
    print(f'\n== Spikes (a day at least 3 times the median of the 28 days before and {args.spike_min:g} over it)')
    if not found:
        print('none')
        return
    total = sum(p[0] for p in series.values())
    in_spikes = sum(v for _, v, _ in found)
    print(f'{len(found)} spike day(s): {number(in_spikes)} of {number(total)} in the range'
          f' ({in_spikes / total * 100:.0f}%)' if total else '')
    for day, value, baseline in sorted(found, key=lambda f: -f[1])[:15]:
        print(f'{day.isoformat()} ({day.strftime("%a")}): {number(value)} (median before: {baseline:g})')
        if args.spike_pages:
            filters = [x for f in args.filter for x in ('--filter', f)]
            if args.source == 'gsc':
                _, rows = google('gsc', '--dimensions', 'page', '--type', args.type, '--from', day.isoformat(),
                                 '--to', day.isoformat(), '--limit', '3', *filters)
                for r in rows:
                    print(f'    {r[1]:>6} clicks  {r[0]}')
            else:
                _, rows = google('ga4', '--dimensions', 'sessionSource,landingPage', '--metrics', args.metric,
                                 '--from', day.isoformat(), '--to', day.isoformat(), '--limit', '3', *filters)
                for r in rows:
                    print(f'    {r[2]:>7} {args.metric}  {r[0]}  {r[1]}')


def recent(series, is_gsc):
    last = max(series)
    start = last - 27 * DAY
    periods = [('last 28 days', start), ('28 days before', start - 28 * DAY), ('same 28 days a year before', start - 364 * DAY)]
    print('\n== Last 28 days (the year before: 364 days earlier, same weekdays)')
    base = None
    for label, begin in periods:
        points = window(series, begin, 28)
        if len(points) < 28:
            print(f'{label:<28} {begin.isoformat()}..{(begin + 27 * DAY).isoformat()}: not in the range')
            continue
        value, impressions = totals(points)
        line = f'{label:<28} {begin.isoformat()}..{(begin + 27 * DAY).isoformat()}: {number(value):>9}'
        if is_gsc:
            line += f'  impressions {number(impressions):>10}  CTR {ctr(value, impressions)}'
        if base is not None:
            line += f'  (last 28 days {pct(base, value).strip()})'
        else:
            base = value
        print(line)


def main():
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('source', choices=['gsc', 'ga4'])
    parser.add_argument('--type', default='web', choices=['web', 'discover', 'googleNews', 'news', 'image', 'video'])
    parser.add_argument('--metric', default='sessions')
    parser.add_argument('--from', dest='start')
    parser.add_argument('--to', dest='end')
    parser.add_argument('--filter', action='append', default=[])
    parser.add_argument('--threshold', type=float, default=0.12, help='level shift threshold (0.12 = 12%%)')
    parser.add_argument('--min-level', type=float, default=50, help='smallest typical week a shift is measured on')
    parser.add_argument('--spike-min', type=float, default=30, help='how much over the median a spike must be')
    parser.add_argument('--spike-pages', action='store_true',
                        help='the top pages of each spike (Analytics: source and landing page)')
    args = parser.parse_args()
    today = dt.date.today()
    args.start = dt.date.fromisoformat(args.start) if args.start else today - 480 * DAY
    args.end = dt.date.fromisoformat(args.end) if args.end else today - (3 if args.source == 'gsc' else 1) * DAY
    series = load(args)
    is_gsc = args.source == 'gsc'
    what = f'Search Console, {args.type} clicks' if is_gsc else f'Analytics, {args.metric}'
    print(f'{what}, {min(series).isoformat()} to {max(series).isoformat()}'
          + (f', filters: {", ".join(args.filter)}' if args.filter else ''))
    months_table(series, is_gsc)
    weeks_table(series, is_gsc)
    level_shifts(series, is_gsc, args.threshold, args.min_level)
    spikes(series, args)
    recent(series, is_gsc)


if __name__ == '__main__':
    main()
