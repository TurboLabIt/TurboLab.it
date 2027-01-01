---
name: tli-lighthouse
description: >-
  Measure a TurboLab.it page's loading performance with Lighthouse: the lab Core Web Vitals (LCP, CLS, TBT, FCP)
  and the performance score, on a dev copy or on production. Use this skill whenever speed or layout stability is
  the question: "is it slower now", "check the Core Web Vitals", "did this change hurt performance", "run
  Lighthouse", "what's the LCP", or before and after touching CSS, fonts, images, scripts, ad slots or anything in
  the page's head. It carries a runner that takes several runs, alternates the pages being compared and reports
  medians, because a single run on a dev box is noise.
---

# Measuring a page with Lighthouse

`scripts/lighthouse.mjs` loads a page several times in Chrome, with a throttled network and CPU, and reports the
medians. These are lab figures: good for comparing two versions of a page, not a promise of what visitors get. It
needs network access to npm (`npx` fetches Lighthouse, at the version pinned in the script: figures compare only when
the same version made them), and it uses the Chrome and the launch flags of the `tli-browser-test` skill.

```bash
L=.claude/skills/tli-lighthouse/scripts/lighthouse.mjs
node $L https://dev0.turbolab.it/                                    # 5 runs, mobile profile, medians
node $L https://dev0.turbolab.it/ https://dev0.turbolab.it/1939      # two pages, runs alternated
node $L <url> --runs 7 --desktop --block-consent --json <file> --keep <folder>
```

- `--runs N`: 5 by default. Fewer than 5 is a smoke test, not a measurement. A run takes 10 to 20 seconds.
- `--desktop`: Lighthouse's desktop profile. The default is the mobile one, which is the harder and the one Google
  ranks by.
- `--block-consent`: keeps the consent dialog off, to measure the site's own code. Without it you measure what a
  first-time visitor gets, dialog included.
- `--json FILE`: the medians and every run's figures, to keep for a later comparison.
- `--keep DIR`: Lighthouse's full report of every run.

**The ads never load**, with any option: in a headless browser each one would count as a fake view (`docs/ads.md`).
What they cost, and what they move when they arrive, shows only in the field data (below). Analytics' tag does load, and
weighs as it does for a reader, but what it sends is blocked.

For each address it prints every run, then the median with the lowest and the highest value of each metric, and
`ttfb`: how long the server took to answer in that run.

## What makes a comparison valid

On a dev box the figures move by themselves, and it looks exactly like a regression: while another session runs its
tests or a build, the server answers in seconds instead of a fraction of one. FCP and LCP of that run go up by as
much, and the score drops by tens of points.

- **Compare medians of 5 runs or more**, never two single runs.
- **Compare under the same conditions.** Two addresses given together are measured in turn, so a busy minute hits
  both. For a before and after of the same address, measure both states close in time.
- **Know what your change can move.** A change in the browser (CSS, a script, an image) can't change `ttfb`. If
  `ttfb` differs between the two outputs, the box did, and the comparison isn't valid yet; likewise if only FCP and
  LCP moved, by the same amount.
- **The script says when the box was busy**: a NOTE under the address when one run's `ttfb` is more than double
  the median (over 200 ms, if the median is under 100). Run it again, with more runs. The `tli-dev0-doctor` skill
  tells what state the box is in.
- **Absolute figures on a dev copy are worse than production's**: the Symfony toolbar is on the page, nothing is
  cached, and the box is small. Judge a change by the difference, and take the absolute figures from production.

## Production

`node $L https://turbolab.it/<page>` measures the live site: it is one page load per run, like a visitor's. Use it
for the figures that count, and for a change that is already deployed. External testing services can't reach a
dev copy (it isn't on the public DNS), so a dev copy is measured from the box itself, with this script.

## Reading the result

- **CLS is the one to protect here**: ads and web fonts are what moved the layout in the past. A CLS that rises
  after a change in the head, in the fonts or around an ad slot is that change until proven otherwise.
- **The LCP element may be text.** On an article page it was the title: then what delays it is the CSS and font
  chain, not an image.
- **On a dev copy, Symfony's debug toolbar moves the layout too**: a CLS of about 0.036 now and then is its own.
- **On dev0, a constant desktop CLS of about 0.02 (at 1200-1366 px) isn't a regression either**: the site
  shows in DejaVu Sans there, wider than readers' fonts, and the user bar wraps onto two lines. How to compare with
  real metrics: the `tli-browser-test` skill.
- **What real visitors get** is in Search Console, `Core Web Vitals` report, over the last 28 days: it isn't in the API,
  so ask the user to read it. A fix shows there about four weeks after the deploy.
- To see what Lighthouse saw, pass `--keep <folder>`. In a run's report, `audits['lcp-breakdown-insight']` names the
  LCP element and where its time went, and `audits['cls-culprits-insight']` and `audits['layout-shifts']` name what
  moved.

The script refuses addresses outside `turbolab.it` unless `--any-site` is given, like the browser skill, and
leaves no browser or temporary folder behind.
