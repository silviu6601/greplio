#!/usr/bin/env python3
"""FINAL-CANDIDATE-02.1: redesigned Section 1 on scoring standard 1.2.

Reads FINAL-CANDIDATE-02 (never written) and the private evaluation JSON, and writes only
customer-safe files. Run with: python3 -I scripts/build-design-final-candidate-02-1.py
"""
import html, json, pathlib, re, subprocess

SRC = pathlib.Path('public/design-final-candidate-02-vlad-growth-report/index.html')
NAME = 'design-final-candidate-02-1-vlad-growth-report'
OUT = pathlib.Path('public') / NAME
STORE = pathlib.Path('storage/app/private/profile-score')
e = html.escape
half_up = lambda v: int(v + 0.5 + 1e-9)
load = lambda f: json.loads((STORE / f).read_text())

config = json.loads(subprocess.check_output(['php', 'artisan', 'tinker', '--execute', 'echo json_encode(config("profile_score"));'], text=True))
data, old = load('vlad.json'), load('vlad-1.1.json')
records = {f"{r['category_id']}.{r['check_id']}": r for r in data['records']}
categories, overall = data['categories'], data['overall']
assert overall['status'] == 'scored'

# Findings are written for these states; the build fails if the evidence changes.
for check, state in {'contact.consistency': 'FAIL', 'categories.primary_accurate': 'PASS', 'description.accuracy_compliance': 'PARTIAL',
                     'description.core_business': 'PARTIAL', 'description.offerings': 'UNKNOWN', 'keywords.natural_language': 'FAIL',
                     'reviews.response_coverage': 'PASS', 'photos.authenticity': 'FAIL', 'photos.quality': 'PASS', 'photos.recency': 'UNKNOWN', 'posts.recency': 'UNKNOWN', 'services.exists': 'UNKNOWN', 'products.exists': 'NOT_APPLICABLE', 'hours.complete': 'PASS'}.items():
    assert records[check]['state'] == state, (check, records[check]['state'])
assert '58.5' in records['reviews.count']['explanation'] and len(data['competitor_benchmark']) == 12
assert '50.5' in records['photos.quantity']['explanation']
review = data['photo_review']
assert review['reviewed'] == 4 and review['total'] == 6 and [i['kind'] for i in review['raw']['images']].count('own_work') == 0

FINDINGS = {  # (finding, recommendation, link)
    'categories': ('Your primary category, Handyman, matches the work shown on your website. No additional categories are visible.', 'Confirm your additional categories.', None),
    'services': ('No service list is visible in the public data. Your website advertises plumbing, electrical work, carpentry, heating and air conditioning, and TV mounting.', 'Confirm which of these you offer so Greplio can prepare the list.', ('#move-services', 'Confirm your services')),
    'keywords': ('Your business name and website page titles read like lists of keywords. Your website names New York City and the Upper West Side.', 'Confirm your services, then describe each one in plain sentences on your website.', ('#move-services', 'Confirm your services')),
    'description': ('Your description calls you the best handyman in NYC but does not say which jobs you do.', 'Replace the claim with the jobs you confirm.', ('#move-services', 'Preview a description')),
    'contact': ('Your Google listing shows a number ending 2054. Your website shows one ending 3330.', 'Confirm which number customers should call, then use it in both places.', ('#move-contact', 'See the contact check')),
    'hours': ('Your listing shows open 24 hours every day. Your website offers 24-hour emergency service.', 'Confirm these hours are right, including holidays.', None),
    'reviews': ('You have 1 public review (5.0 stars), which you replied to with “Thank you”. The median for 12 comparable listings is 58.5.', 'Ask every recent customer for an honest review and reply to what each one says.', ('#move-reviews', 'See the review plan')),
    'photos': ('Your profile has 6 public photos. The median for 12 comparable listings is 50.5. The 4 photos we could view look like stock images or a graphic, not your own jobs. The latest photo date could not be verified.', 'Photograph your own work: you or your team on a real job, a completed repair and a before-and-after pair, naming only services you offer. Leave out customer details.', ('photo-evidence.html', 'See the photo evidence')),
    'posts': ('No posts were returned from the public data. That does not prove you have never posted.', 'Confirm whether you post. If not, start with a short update about one service you offer, with a clear way to contact you.', ('posts-evidence.html', 'See the post evidence')),
    'products': ('Your listing is a handyman service, so a product list is not expected.', 'No action needed. Services are assessed separately.', ('products-evidence.html', 'Why it does not apply')),
    'actions': ('Customers can call you or visit your website. Profile attributes are not visible.', 'Confirm which attributes are true for your business.', None),
}

def score_cell(c):
    band, coverage = c['band'], half_up(c['coverage'] or 0)
    if c['status'] == 'not_applicable':
        value, label, width, status = 'Does not apply', '', 0, 'Not counted in the score'
    elif c['score'] is None:
        value, label, width, status = 'Needs verification', '', 0, f'{coverage}% of checks verified'
    else:
        value, label, width = f"{c['display']}%", band['label'], c['display']
        status = 'All checks verified' if coverage == 100 else f'{coverage}% of checks verified'
    label = f' <span class="ps-label" style="color:{band["text"]}">{label}</span>' if label else ''
    return (f'<strong class="ps-value" style="color:{band["text"]}">{value}</strong>{label}'
            f'<span class="ps-bar" aria-hidden="true"><i style="width:{width}%;background:{band["color"]}"></i></span><small>{status}</small>')

def order(item):
    c = item[1]
    group = 2 if c['status'] == 'not_applicable' else (1 if c['score'] is None else 0)
    return (group, c['score'] if c['score'] is not None else -c['weight'])

rows = []
for number, (key, c) in enumerate(sorted(categories.items(), key=order), 1):
    found, action, link = FINDINGS[key]
    more = f' <a href="{link[0] if link[0].startswith("#") else "https://dev.greplio.com/" + NAME + "/" + link[0]}">{link[1]}</a>' if link else ''
    rows.append(f'''            <tr data-category="{key}" data-status="{c['status']}">
              <th scope="row"><span class="ps-num">{number}.</span> {e(c['label'])}</th>
              <td data-label="Optimization score">{score_cell(c)}</td>
              <td data-label="What we found">{e(found)}</td>
              <td data-label="Why it matters to customers">{e(c['why'])}</td>
              <td data-label="Recommended improvement">{e(action)}{more}</td>
            </tr>''')

LINKS = {'trust': ('#move-reviews', 'See the review plan'), 'reach': ('#move-contact', 'See the contact check'), 'services': ('#move-services', 'Confirm your services')}
opportunities = data['opportunities']
assert len(opportunities) == 3
priority = ''.join(f'''
          <li>
            <a href="{LINKS[o['key']][0]}">
              <span class="priority-index" aria-hidden="true">{i}</span>
              <span class="priority-copy"><strong>{e(o['title'])}</strong> <span>{e(o['observation'])}</span> <em>{e(o['why'])}</em></span>
            </a>
          </li>''' for i, o in enumerate(opportunities, 1))

STATE = {'PASS': 'Met', 'PARTIAL': 'Partly met', 'FAIL': 'Not met', 'UNKNOWN': 'Not verified', 'NOT_APPLICABLE': 'Does not apply'}
breakdown = ''.join(
    f'<h4>{e(c["label"])} · weight {c["weight"]}</h4><ul>' + ''.join(
        f'<li><strong>{STATE[r["state"]]}</strong> · {e(config["categories"][key]["checks"][r["check_id"]]["pass"])}</li>' for r in data['records'] if r['category_id'] == key) + '</ul>'
    for key, c in categories.items())

cov, band = half_up(overall['coverage']), overall['band']
prepared = data['prepared']
scale = ''.join(f'<li><i style="background:{b["color"]}"></i>{r} {b["label"]}</li>' for b, r in zip(config['bands'], ['90–100%', '80–89%', '70–79%', '60–69%', '0–59%']))

source = SRC.read_text()
start, end = source.index('<section class="hero"'), source.index('<section id="be-discovered"')
panel = re.search(r'      <div class="card opening-panel">.*?(?=      <div class="opportunity-card">)', source[start:end], re.S).group(0)

# The same measurements, explained once each.
panel = re.sub(r'\s*<div class="visibility-breakdown".*?</div>', '', panel, flags=re.S)
meanings = ['In most sampled places, other listings appear in the first three, where customers see them first.',
            'In most sampled places, someone searching for handyman services would not find this listing in the first 20 results.',
            'People comparing prices did not see this listing in the first 20 results at any sampled place.']
found = iter(meanings)
panel, n = re.subn(r'<p class="visibility-meaning">.*?</p>', lambda m: f'<p class="visibility-meaning">{next(found)}</p>', panel, flags=re.S)
assert n == 3
panel, n = re.subn(r'<div class="opening-panel-head">.*?<p class="section1-plain">.*?</p>',
                   '<p class="kicker">3 · Google visibility</p>\n        <h2 id="visibility-title">How easily can customers find you on Google?</h2>\n        <p class="section1-plain">Each search was checked from 100 places around your 72nd Street listing. These are places searched, not customers. Your score above does not include these rankings.</p>', panel, flags=re.S)
assert n == 1

hero = f'''<section class="hero" id="growth-summary" aria-labelledby="growth-title">
    <div class="container">
      <div class="hero-top">
        <div class="business-identity" aria-label="Reported business">
          <span class="biz-avatar" aria-hidden="true">V</span>
          <span class="business-identity-text">
            <strong>{e(data['display_name'])}</strong>
            <span>158 W 72nd St, New York, NY 10023</span>
            <span>Observed December 23, 2026</span>
          </span>
        </div>
        <p class="kicker">1 · Personalized growth summary</p>
        <h1 id="growth-title">Customers near you often see other handymen first. Here are three changes to help more customers find and choose you.</h1>
      </div>

      <div class="card ps-overall" id="profile-score">
        <div class="ps-ring" role="img" aria-label="{overall['display']} percent, {band['label']}" style="background:radial-gradient(closest-side,#fff 78%,transparent 80% 100%),conic-gradient({band['color']} {overall['display']}%,#E5E7EB 0)"><span style="color:{band['text']}">{overall['display']}%</span></div>
        <div>
          <h2>Greplio Profile Optimization Score</h2>
          <p class="ps-status" style="color:{band['text']}">{overall['display']}% — {band['label']}</p>
          <p>Public profile assessment. {cov}% of applicable checks verified.</p>
        </div>
      </div>

      <nav id="growth-priorities" class="priority-panel" aria-labelledby="priority-title">
        <h2 id="priority-title">What deserves your attention first</h2>
        <ol class="priority-list">{priority}
        </ol>
        <p class="ps-also">Also check your listing name. It includes a list of services, which may break Google’s naming rules.</p>
      </nav>

      <div class="card ps-table-card">
        <p class="kicker">2 · Profile optimization</p>
        <h2 id="ps-table-title">How well is your Google profile optimized?</h2>
        <table class="ps-table" aria-labelledby="ps-table-title">
          <thead><tr><th scope="col">Evaluated element</th><th scope="col">Optimization score</th><th scope="col">What we found</th><th scope="col">Why it matters to customers</th><th scope="col">Recommended improvement</th></tr></thead>
          <tbody>
{chr(10).join(rows)}
          </tbody>
        </table>
        <ul class="ps-legend" aria-label="Score colors">{scale}<li><i style="background:{config['incomplete_band']['color']}"></i>Good so far: high, not fully verified</li><li><i style="background:{config['unknown_band']['color']}"></i>Needs verification</li></ul>
        <details id="score-prepared" class="ps-details">
          <summary>Review request and photo checklist drafts</summary>
          <p>Drafts for you to check. Nothing is sent or published.</p>
          <h4>Review request, for every customer, with no incentive</h4>
          <p>{e(prepared['review_request'])}</p>
          <h4>Photo checklist</h4>
          <ul>{''.join(f'<li>{e(item)}</li>' for item in prepared['photo_checklist'])}</ul>
        </details>
        <details id="score-method" class="ps-details">
          <summary>How your score is calculated</summary>
          <ul>
            <li>Greplio compares your public profile with a documented checklist (version {config['version']}, awaiting approval).</li>
            <li>Eleven areas have different weights. Areas that do not apply to your business are left out. An area gets a percentage when at least {half_up(config['category_coverage_minimum'])}% of its checks are verified.</li>
            <li>Information that cannot be seen or confirmed is left out. It is not counted as missing or as met.</li>
            <li>Until every check is verified, a high result reads “Good so far”.</li>
            <li>This is not a Google score or a ranking prediction. It does not measure calls, visits or customers.</li>
          </ul>
          <details id="score-breakdown">
            <summary>See every check</summary>
            {breakdown}
            <p><a href="https://dev.greplio.com/{NAME}/scoring-specification.html">Full scoring specification</a></p>
          </details>
        </details>
      </div>

{panel}    </div>
  </section>

  '''

page = source[:start] + hero + source[end:]

# Section 4 actions follow the same order as the opportunities.
articles = {m.group(1): m.group(0) for m in re.finditer(r' *<article class="card growth-action" id="(move-[a-z]+)">.*?</article>\n', page, re.S)}
assert set(articles) == {'move-contact', 'move-services', 'move-reviews'}
first = min(page.index(a) for a in articles.values())
last = max(page.index(a) + len(a) for a in articles.values())
block = page[first:last]
gaps = block
for a in articles.values():
    gaps = gaps.replace(a, '')
assert not gaps.strip()
order = [LINKS[o['key']][0][1:] for o in opportunities]
page = page[:first] + '\n'.join(re.sub(r'(<span class="action-number" aria-hidden="true">)\d', rf'\g<1>{i}', articles[k]) for i, k in enumerate(order, 1)) + page[last:]

# Sections 2-6 speak as Greplio. Section 7 is untouched.
VOICE = [
    ('I measured how often your 72nd Street listing', 'Greplio measured how often your 72nd Street listing'),
    ('I do not combine them into one business result and I do not assume', 'Greplio does not combine them into one business result or assume'),
    ('<h3>What I cannot know</h3>', '<h3>What cannot be known</h3>'),
    ('I do not know everything each customer weighs and I do not claim any competitor is taking your customers.', 'It is not possible to know everything each customer weighs, and nothing here shows that a competitor is taking your customers.'),
    ('I cannot tell from public data which are current, so I will not call either one wrong.', 'Public data does not show which are current, so neither is called wrong.'),
    ('I do not assume it is yours.', 'Greplio does not assume it is yours.'),
    ('What I need from you', 'What Greplio needs from you'),
    ('Once you confirm, I can prepare', 'Once you confirm, Greplio can prepare'),
    ('what I observed, why it could matter', 'what was observed, why it could matter'),
    ('Public data cannot tell me which details are current, and I do not claim customers were lost.', 'Public data does not show which details are current, and nothing here shows customers were lost.'),
    ('and tell me whether the second listing at 254 W 98th St is yours. I will not assume it is unless you confirm it.', 'and whether the second listing at 254 W 98th St is yours. Greplio will not assume it is unless you confirm it.'),
    ('I used the public listing, your website and the sampled searches.', 'Greplio used the public listing, your website and the sampled searches.'),
    ('I did not write another reply', 'Greplio did not write another reply'),
    ('I will read what your profile already holds.', 'Greplio will read what your profile already holds.'),
    ('I will use your answers to update the drafts.', 'Greplio will use your answers to update the drafts.'),
    ('so I will not promise or schedule', 'so Greplio will not promise or schedule'),
    ('I will show how many extra jobs', 'Greplio will show how many extra jobs'),
    ('<h3>What I will not claim</h3>', '<h3>What Greplio will not claim</h3>'),
    ('I will not claim every change caused a result.', 'Greplio will not claim every change caused a result.'),
    ('I cannot promise rankings, calls or revenue.', 'Greplio cannot promise rankings, calls or revenue.'),
]
cut = page.index('<section id="get-started"')
head, tail = page[:cut], page[cut:]
for before, after in VOICE:
    assert head.count(before) >= 1, before
    head = head.replace(before, after)
page = head + tail

OLD_NUMBERS = {'be-discovered': 2, 'be-chosen': 3, 'be-contacted': 4, 'prepared-work': 5, 'monthly-management': 6, 'get-started': 7}
for section, was_number in OLD_NUMBERS.items():
    at = page.index(f'<section id="{section}"')
    label = f'<p class="kicker">{was_number} · '
    found = page.index(label, at)
    assert found - at < 400, section
    page = page[:found] + f'<p class="kicker">{was_number + 2} · ' + page[found + len(label):]
assert page.count('in Section 2') == 1
page = page.replace('in Section 2', 'in Section 4')

assert page.count('FINAL-CANDIDATE-01') == 3
page = page.replace(' · Design FINAL-CANDIDATE-01', '').replace(' | FINAL-CANDIDATE-01', '')
assert 'FINAL-CANDIDATE' not in page

CSS = '''<style id="profile-score-css">
#growth-summary .hero-top { max-width: none; }
#growth-summary h1 { margin: 6px 0 0; }
#growth-summary .kicker { margin-top: 10px; }
.ps-num { color: var(--purple-700); }
.ps-overall { display: flex; gap: 18px; align-items: center; margin-top: 16px; padding: 18px; }
.ps-overall h2, .ps-table-card h2, .opening-panel h2 { margin: 0 0 6px; font-size: 19px; line-height: 1.3; }
.ps-overall p { margin: 0 0 4px; font-size: 15px; }
.ps-status { font-weight: 800; font-size: 18px !important; }
.ps-ring { flex: 0 0 auto; width: 112px; height: 112px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 30px; font-weight: 800; }
.ps-overall + .priority-panel { margin-top: 14px; }
.priority-copy span, .priority-copy em { display: block; }
.priority-copy em { font-style: normal; color: var(--ink-soft); }
.ps-also { margin: 10px 0 0; font-size: 14px; color: #854D0E; }
.ps-table-card { margin-top: 14px; padding: 16px; }
.ps-table { width: 100%; table-layout: fixed; border-collapse: collapse; font-size: 14px; line-height: 1.45; }
.ps-table th, .ps-table td { padding: 12px 8px; border-top: 1px solid var(--line); text-align: left; vertical-align: top; overflow-wrap: break-word; }
.ps-table thead th { font-size: 12px; color: var(--ink-soft); }
.ps-table thead th:nth-child(1) { width: 15%; }
.ps-table thead th:nth-child(2) { width: 17%; }
.ps-table thead th:nth-child(3) { width: 25%; }
.ps-table thead th:nth-child(4) { width: 18%; }
.ps-value { font-size: 19px; }
.ps-label { display: block; font-weight: 700; font-size: 13px; }
.ps-bar { display: block; height: 8px; margin: 6px 0 4px; border-radius: 99px; background: #E5E7EB; overflow: hidden; }
.ps-bar i { display: block; height: 100%; }
.ps-table td small { color: var(--ink-soft); }
.ps-legend { display: flex; flex-wrap: wrap; gap: 6px 14px; margin: 10px 0; padding: 0; list-style: none; font-size: 12.5px; }
.ps-legend i { display: inline-block; width: 11px; height: 11px; margin-right: 5px; border-radius: 3px; }
.ps-details summary { min-height: 44px; padding: 10px 0; cursor: pointer; font-weight: 700; color: var(--purple-700); }
.ps-details ul { padding-left: 18px; font-size: 14px; }
.ps-details h4 { margin: 14px 0 4px; }
.opening-panel { margin-top: 14px; }
@media (max-width: 860px) {
  .ps-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
  .ps-table, .ps-table tbody, .ps-table tr, .ps-table th, .ps-table td { display: block; width: auto; }
  .ps-table tr { margin-top: 12px; padding: 14px; border: 1px solid var(--line); border-radius: 14px; }
  .ps-table th, .ps-table td { padding: 6px 0; border: 0; }
  .ps-table tbody th { font-size: 16px; }
  .ps-table td::before { content: attr(data-label); display: block; font-size: 12px; font-weight: 700; color: var(--ink-soft); }
}
@media (max-width: 380px) { .ps-overall { flex-direction: column; align-items: flex-start; } }
</style>'''
page, n = re.subn(r'<style id="profile-score-css">.*?</style>', lambda m: CSS, page, flags=re.S)
assert n == 1
page = page.replace('design-final-candidate-02-vlad-growth-report', NAME)

OUT.mkdir(exist_ok=True)
(OUT / 'index.html').write_text(page)
(OUT / 'previous.html').write_text(source)

# ---- Customer-safe documents ----
def doc(title, body):
    return f'<!doctype html><html lang="en-US"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>{e(title)}</title><style>body{{font:15px/1.5 system-ui,sans-serif;max-width:1000px;margin:24px auto;padding:0 16px;color:#171226}}table{{border-collapse:collapse;width:100%;margin:10px 0 24px;display:block;overflow-x:auto}}td,th{{border:1px solid #e7e1f1;padding:6px 8px;text-align:left;vertical-align:top}}img{{max-width:100%;border:1px solid #ddd}}a{{color:#4f1ca3;overflow-wrap:anywhere}}</style></head><body><h1>{e(title)}</h1>{body}</body></html>'

def table(head, body_rows):
    return '<table><tr>' + ''.join(f'<th>{h}</th>' for h in head) + '</tr>' + ''.join('<tr>' + ''.join(f'<td>{c}</td>' for c in r) + '</tr>' for r in body_rows) + '</table>'

f = config['formulas']
SOURCES = {'G-STRENGTH': 'https://support.google.com/business/answer/15691556', 'G-RANK': 'https://support.google.com/business/answer/7091', 'G-GUIDE': 'https://support.google.com/business/answer/3038177', 'G-CAT': 'https://support.google.com/business/answer/7249669', 'G-INFO': 'https://support.google.com/business/answer/3039617', 'G-SERV': 'https://support.google.com/business/answer/9455399', 'G-PHOTO': 'https://support.google.com/business/answer/6103862', 'G-BIZPHOTO': 'https://support.google.com/business/answer/6123536', 'G-POST': 'https://support.google.com/business/answer/7342169', 'G-PROD': 'https://support.google.com/business/answer/9124203', 'G-REV': 'https://support.google.com/business/answer/3474122', 'BL-SCORE': 'https://help.brightlocal.com/hc/en-us/articles/34794676172050-How-is-the-Location-Score-calculated', 'BL-AUDIT': 'https://help.brightlocal.com/hc/en-us/articles/7220569813266-How-do-you-work-out-that-a-section-is-Good-OK-or-Poor-in-a-Local-Search-Audit-report'}
BASIS = {'google_requirement': 'Google requirement', 'google_recommendation': 'Google recommendation', 'conversion_practice': 'Customer conversion practice', 'competitor_benchmark': 'Competitor benchmark', 'greplio_standard': 'Greplio standard', 'ai_assessment': 'Qualitative review against a written rubric'}
spec = f'''<p>Version <strong>{config['version']}</strong>, proposed. Greplio’s own standard, not Google’s ranking weights. An earlier version is superseded.</p>
<h2>Principles</h2><ul><li>Owner-first communication; the main commercial aim is helping the business attract customers.</li><li>Profile optimization, Google Maps rankings and customer activity are separate measures.</li><li>Rankings are genuine 10×10 measurements. Nothing is invented.</li><li>Calculation is deterministic. Greplio’s own research never earns a business points.</li><li>No arbitrary research or provider budget cap limits an assessment.</li><li>Accepted report versions are preserved.</li></ul>
<h2>Weights</h2>{table(['Area', 'Weight'], [[e(c['label']), c['weight']] for c in config['categories'].values()])}
<h2>Calculation</h2><ul>
<li>Met 100%, partly met 50%, not met 0%. Not verified is left out of the score and lowers coverage. Does not apply is left out of both.</li>
<li>Area score = assessed points earned / assessed weight. An area gets a percentage from {half_up(config['category_coverage_minimum'])}% coverage.</li>
<li>Overall = earned weighted points / assessed weighted points, unrounded. Below {half_up(config['overall_coverage_minimum'])}% coverage the number is marked preliminary. An unidentified listing or nothing verified gives no number.</li>
<li>Half-up rounding for display. Colors: 90–100 dark green, 80–89 light green, 70–79 yellow, 60–69 orange, 0–59 red, unknown gray. Under full coverage, 80 and above reads “Good so far” in light green.</li></ul>
<h2>Continuous measures (exceptions to met / partly met / not met)</h2><ul>
<li>Review count: min(1, reviews / median) of at least {f['review_count_min_competitors']} independent, same-category listings within {half_up(f['competitor_max_distance_km'])} km. The audited business, its domain or name, an unresolved related address, repeats and unidentified listings are excluded.</li>
<li>Rating: adjusted = (n × rating + {f['rating_prior_weight']} × {f['rating_prior_mean']}) / (n + {f['rating_prior_weight']}); score = (adjusted − {f['rating_floor']}) / (5 − {f['rating_floor']}).</li>
<li>Review recency (stepped): met within {f['recency_pass_days']} days, partly within {f['recency_partial_days']}.</li>
<li>Photo quantity: min(1, public photos / median of at least {config['photo_benchmark_min_competitors']} comparable listings).</li>
<li>Newest business photo: {', '.join(f'≤{d} days {int(v*100)}%' for d, v in config['recency_steps']['photos'].items())}, older 0%. Customer photos never count.</li>
<li>Newest post: {', '.join(f'≤{d} days {int(v*100)}%' for d, v in config['recency_steps']['posts'].items())}, older 0%. Activity: posts in 90 days / {config['posts_target_per_90_days']}. Consistency: 30-day periods with a post / 3. Next step: share of posts with a button or link.</li>
<li>These targets are Greplio maintenance standards, not Google requirements or ranking factors. Seasonal businesses may justify different targets; none is adjusted automatically yet.</li>
<li>Reply coverage: replied / accessible reviews, labelled sample or complete.</li>
<li>Service coverage: confirmed offerings listed / confirmed offerings.</li>
<li>No reviews yet: recency and reply checks do not apply. Age of business is not penalized separately; the review count stays a measure of how much customers can read.</li></ul>
<h2>Applicability</h2><p>Services and products are separate. Products do not apply to service businesses, restaurants, hotels and similar (menus and ordering sit under customer actions). A category the rules do not recognize stays unverified.</p>
<h2>Monthly reassessment</h2><p>Each month: read the listing, reviews, photos and posts again; review new images; keep the previous result; report only measured changes, with the standard version. A change of standard is never reported as progress. Scheduling is not built yet.</p>
<h2>Owner confirmation</h2><p>A service on a website is advertised, not confirmed. Without confirmed offerings these stay unverified: matching searches to services, website content for priority services, and whether the description covers primary services. An unresolved second listing leaves listing association unverified. Matching between listing and website is “publicly corroborated”, never “owner confirmed”.</p>
<h2>Priority order</h2><p>Area weight × customer value × share of points not earned. A commercially important gap that is not yet verified counts at {half_up(config['unverified_gap_share']*100)}%. Each opportunity needs an observation about that business.</p>
<h2>Every check</h2>''' + table(['Area', 'Weight', 'Basis', 'Sources', 'Met', 'Partly met', 'Not met'], [[e(c['label']), d['weight'], BASIS[d['basis']], ', '.join(d['sources']), e(d['pass']), e(d['partial'] or '—'), e(d['fail'])] for c in config['categories'].values() for d in c['checks'].values()]) + '<h2>Sources</h2><p>No source gives these weights; a source supports why a check exists. GR = Greplio’s own decision.</p><ul>' + ''.join(f'<li>{k}: <a href="{u}">{u}</a></li>' for k, u in SOURCES.items()) + '</ul>'
(OUT / 'scoring-specification.html').write_text(doc('Greplio Profile Optimization Score', spec))

# Independent recalculation from the atomic results, without the PHP engine.
def recalculate(run):
    total = assessed = earned = 0.0
    for key, category in config['categories'].items():
        rows_ = [r for r in run['records'] if r['category_id'] == key]
        applicable = sum(r['weight'] for r in rows_ if r['applicable'])
        got = sum(r['weight'] for r in rows_ if r['earned_points'] is not None)
        points = sum(r['earned_points'] or 0 for r in rows_)
        if applicable:
            total += category['weight']; assessed += category['weight'] * got / applicable; earned += category['weight'] * points / applicable
    return 100 * earned / assessed, 100 * assessed / total

score_now, cover_now = recalculate(data)
assert abs(score_now - overall['score']) < 1e-9 and abs(cover_now - overall['coverage']) < 1e-9

def checks_table(key):
    return table(['Check', 'Share of area', 'Result', 'What the evidence shows'], [
        [e(config['categories'][key]['checks'][r['check_id']]['pass']), f"{r['weight']}%", STATE[r['state']], e(r['explanation'])]
        for r in data['records'] if r['category_id'] == key])

def area(key):
    c = categories[key]
    value = 'Does not apply' if c['status'] == 'not_applicable' else ('Needs verification' if c['score'] is None else f"{c['display']}% {c['band']['label']}")
    return f"<p><strong>{e(c['label'])}: {value}</strong> · {half_up(c['coverage'] or 0)}% of checks verified · weight {c['weight']} of 100</p>" + checks_table(key)

median_rows = sorted(data['competitor_benchmark'], key=lambda r: r['photos'])
(OUT / 'photo-evidence.html').write_text(doc('Photo assessment evidence', area('photos') +
    '<h2>Measured</h2>' + table(['Item', 'Value', 'Source and date'], [
        ['Public photos', '6', 'Public listing, 24 December 2026'], ['Photos that could be viewed', '4, all credited to the business', 'Google Places lookup, 24 December 2026'],
        ['Customer-uploaded photos', 'Not verified', 'The other 2 were not returned'], ['Latest photo date; photos added in 30 or 90 days', 'Not available', 'Public sources give no upload dates'],
        ['Videos', 'Not available', 'Not returned'], ['Logo', 'A profile image is shown', 'Public listing'], ['Cover photo chosen by owner', 'Not verifiable publicly', '—']]) +
    '<h2>Photos reviewed</h2><p>Greplio judged appearance only. It cannot prove where a picture came from; please correct this if the photos are yours. Images are not republished here.</p>' +
    table(['#', 'What it shows', 'Appearance', 'Clarity'], [[i, e(x['description']), {'own_work': 'Own work', 'generic': 'Looks like a stock or staged image', 'illustration': 'Graphic or illustration', 'unclear': 'Unclear'}[x['kind']], x['quality'].title()] for i, x in enumerate(review['raw']['images'], 1)]) +
    '<h2>Suggested photos</h2><ul>' + ''.join(f'<li>{e(x)}</li>' for x in review['raw']['suggestions']) + '</ul>' +
    '<h2>Comparable listings</h2><p>Total public photos, including customer photos. Median 50.5. Vlad: 6.</p>' + table(['Listing', 'Public photos'], [[e(r['name']), r['photos']] for r in median_rows])))

peers = load('peers-posts-scored.json')
(OUT / 'posts-evidence.html').write_text(doc('Google post assessment evidence', area('posts') +
    '<p>A posts request for this listing on 24 December 2026 returned no items. An empty public answer is not proof that the business never posted, so nothing is scored.</p>' +
    '<h2>The same rules on comparable listings</h2><p>Real accessible posts read on 24 December 2026, shown to verify the rules. They are samples, not complete histories.</p>' +
    table(['Listing', 'Posts returned', 'Newest', 'Recency', '90-day activity', 'Consistency', 'Next step offered'], [[e(x['name']), x['count'], x['latest'] or '—'] + [STATE[x['states'][k]] if x['count'] else 'Not verified' for k in ['recency', 'activity_90', 'consistency', 'actions']] for x in peers])))

(OUT / 'services-evidence.html').write_text(doc('Services assessment evidence', area('services') + '<h2>Sources, kept separate</h2>' + table(['Source', 'What it shows'], [
    ['Google profile service list', 'Not visible in public data. This does not mean it is empty.'],
    ['Website (advertised, not confirmed)', 'Plumbing, electrical work, carpentry, heating and air conditioning, TV mounting'],
    ['Owner-confirmed', 'None yet. Use the service questionnaire in the report.'],
    ['Sampled searches', 'handyman plumber, handyman services, handyman rates. A search never adds a service by itself.']]) +
    '<p>Why it matters: a customer looking for one of these jobs may not realize you do it.</p>'))

cov_data = load('coverage-1.3.json')
word = {'yes': 'Assessed', 'no': 'Does not apply', 'unknown': 'Needs verification'}
(OUT / 'products-evidence.html').write_text(doc('Products assessment evidence', area('products') +
    '<p>The listing is categorized as Handyman; Google Places types it as a contractor and service. A service business is not penalized for selling no products.</p><h2>How applicability resolves on retained listings</h2>' +
    table(['Category', 'Services', 'Products'], [[e(k), word[v[0]], word[v[1]]] for k, v in cov_data['types'].items()])))

M = 'https://developers.google.com/my-business/reference/'
matrix = [
    ['Photo count', 'Public listing', 'Yes (total)', 'Media list', 'Good total; no split', '24 Dec', 'Zero from the listing is treated as none'],
    ['Photo upload dates', 'Media createTime', 'No', 'Yes', 'Authoritative when connected', 'Not observed', 'Unavailable, not missing'],
    ['Latest business photo; 30/90-day additions', 'Media createTime', 'No', 'Yes', 'Authoritative when connected', 'Not observed', 'Unavailable'],
    ['Photo owner or customer', 'Places author credit; media attribution', 'Sample of up to 10', 'Yes', 'Sample only in public', '24 Dec', 'Unreturned photos are unknown'],
    ['Photo categories, logo, cover', 'Media category', 'Logo image only', 'Yes', 'Public cover choice unverifiable', '24 Dec', 'Unavailable'],
    ['Videos', 'Media format', 'No', 'Yes', '—', 'Not observed', 'Unavailable'],
    ['Posts, dates, buttons, offers, events', 'Public posts request; localPosts', 'Accessible sample', 'Yes, with createTime, callToAction, topicType', 'Sample in public', '24 Dec', 'Empty public answer is unknown; empty connected list is none'],
    ['Services', 'Location serviceItems', 'Usually not returned', 'Yes', 'Good when connected', '23 Dec', 'Unknown publicly; empty connected list is missing'],
    ['Products', 'Profile product editor', 'No', 'No catalogue field found in the location resource', 'Owner confirmation needed', 'Not observed', 'Unknown, never assumed empty'],
    ['Review count and rating', 'Public listing', 'Yes', 'Yes', 'Official aggregate', '23 Dec', 'Zero is none'],
    ['Review dates and replies', 'Public reviews', 'Sample', 'Yes', 'Sample in public', '23 Dec', 'Unavailable'],
    ['Category features (attributes, booking, menu)', 'Listing attributes and links', 'Partial', 'Yes', 'Partial publicly', '23 Dec', 'Unknown']]
links = {'Business Profile media': M + 'rest/v4/accounts.locations.media', 'Business Profile posts': M + 'rest/v4/accounts.locations.localPosts', 'Business Profile locations': M + 'businessinformation/rest/v1/locations', 'Product editor help': 'https://support.google.com/business/answer/9124203', 'Places photos': 'https://developers.google.com/maps/documentation/places/web-service/place-photos'}
(OUT / 'capability-matrix.html').write_text(doc('Research and source capability matrix', '<p>Dates are December 2026. “Connected” describes documented Google fields; no connected profile was available to observe for this business.</p>' +
    table(['Field', 'Data source', 'Public', 'Connected', 'Reliability', 'Observed', 'What an absent value means'], matrix) + '<h2>Documentation</h2><ul>' + ''.join(f'<li><a href="{u}">{k}: {u}</a></li>' for k, u in links.items()) + '</ul>'))

was = old
for text in ['95 of 100', '12 of 100', '0 of 100']:
    assert text in page, text
facts_rows = [
    ['1 public review, 5.0 stars, owner reply “Thank you”', 'Public Google listing'], ['Median 58.5 reviews across 12 comparable listings within 10 km', 'Public listings observed in the sampled searches'],
    ['Listing phone ends 2054, website ends 3330', 'Public listing and business website'], ['Open 24 hours; website offers 24-hour emergency service', 'Public listing and website'],
    ['Description says “best handyman in NYC” and names no job', 'Public listing'], ['Website advertises five kinds of work', 'Website services page; not owner-confirmed'],
    ['6 public photos; median 50.5 for 12 comparable listings', 'Public listings, 24 December 2026'], ['4 photos viewed look like stock images or a graphic', 'Google Places images, Greplio appearance review'],
    ['No posts returned', 'Public posts request, 24 December 2026'], ['95/100 and 16 top three; 12 and 0; 0 and 0', 'Retained 10×10 measurements, 23 December 2026']]
body = f'''<p>Verification by the implementing team against retained public evidence. It is not an independent review.</p>
<h2>Score before and after</h2>{table(['', 'Previous report (standard 1.1)', 'This report (standard ' + config['version'] + ')'], [['Overall', f"{was['overall']['display']}%", f"{overall['display']}%"], ['Exact value', f"{was['overall']['score']:.2f}", f"{overall['score']:.2f}"], ['Verified coverage', f"{was['overall']['coverage']:.2f}%", f"{overall['coverage']:.2f}%"]])}
<p>The two standards use different areas and weights, so the change is not a change in the business. Reasons: research-only and unconfirmed checks no longer count; services and products are separate and products do not apply; photos are now judged on quantity and on what the images show.</p>
<h2>Areas</h2>{table(['Area', 'Previous', 'Now', 'Coverage now'], [[e(c['label']), '—' if was['categories'].get(k, {}).get('display') is None else f"{was['categories'][k]['display']}%", 'Does not apply' if c['status'] == 'not_applicable' else ('Needs verification' if c['display'] is None else f"{c['display']}% {c['band']['label']}"), f"{(c['coverage'] or 0):.1f}%"] for k, c in categories.items()])}
<h2>Recalculation</h2><p>A separate script recalculated the overall score and coverage from the {len(data['records'])} atomic results: {score_now:.4f} and {cover_now:.4f}%, matching the engine.</p>
<h2>Statements in Section 1</h2>{table(['Statement', 'Evidence'], facts_rows)}
<h2>Other retained listings</h2><p>On {cov_data['listings']} latest public reports, fixed rules alone verify {cov_data['min']}%–{cov_data['max']}% of checks; {cov_data['at_least_50']} reach 50%. Their scores would be preliminary and are not reported here.</p>
<h2>Limits</h2><ul><li>Photo dates, the service list and posts are not verifiable from public data.</li><li>Photo appearance was judged on 4 of 6 images.</li><li>No connected profile or owner confirmation was available.</li><li>Independent review is pending.</li></ul>'''
(OUT / 'factual-verification.html').write_text(doc('Factual verification: Vlad Can Fix Anything NYC', body))

shot = lambda folder, n: f'<a href="{folder}{n}.png?v=3"><img src="{folder}{n}.png?v=3" alt="{n}" loading="lazy"></a>'
review = f'''<p><strong>Awaiting independent review and owner approval.</strong></p>
<p><a href="index.html">Report</a> · <a href="index.html" download="greplio-vlad-growth-report.html">Download</a> · <a href="previous.html">Previous version</a> · <a href="factual-verification.html">Factual verification</a> · <a href="scoring-specification.html">Scoring specification</a> · <a href="qa.json">Browser QA</a></p>
<h2>What changed</h2>{table(['Section', 'Change'], [['1', 'Full-width headline; numbered sections and table rows. New order: business, headline, score, three opportunities, five-column table, then Google visibility. Services and Products are separate rows. Photo and post findings use collected evidence. Opening button, paragraph and green card removed.'], ['4, 5, 7, 8', 'Wording (“I” became “Greplio”) and section number.'], ['6', 'Wording, number, and actions reordered to match the opportunities.'], ['9 (was 7)', 'Only its number changed.']])}
<p><a href="photo-evidence.html">Photos</a> · <a href="posts-evidence.html">Posts</a> · <a href="services-evidence.html">Services</a> · <a href="products-evidence.html">Products</a> · <a href="capability-matrix.html">Capability matrix</a></p>
<h2>Desktop, before and after</h2><table style="display:table;table-layout:fixed"><tr><th>Before</th><th>After</th></tr><tr><td>{shot('screenshots/', 'before-opening-1440')}</td><td>{shot('screenshots/', 'opening-1440')}</td></tr></table>
<h2>Mobile, before and after</h2><table style="display:table;table-layout:fixed"><tr><th>Before</th><th>After</th></tr><tr><td>{shot('screenshots/', 'before-opening-390')}</td><td>{shot('screenshots/', 'opening-390')}</td></tr></table>'''
(OUT / 'review.html').write_text(doc('FINAL-CANDIDATE-02.1: before and after', review))
(OUT / 'README.md').write_text('# FINAL-CANDIDATE-02.1\n\nOpen index.html for the report and review.html for the comparison. Scoring standard 1.2 (proposed).\nAwaiting independent review.\n')
print('built', overall['display'], cov, [o['key'] for o in opportunities])
