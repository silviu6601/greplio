#!/usr/bin/env python3
"""FINAL-CANDIDATE-02.2: assessment standard 1.4 on the unchanged 02.1 design.

Reads the published 02.1 page (never written) and private assessment JSON, and writes only
customer-safe pages plus the repository standard. Run: python3 -I scripts/build-design-final-candidate-02-2.py
"""
import html, json, pathlib, re, subprocess

OLD, NAME = 'design-final-candidate-02-1-vlad-growth-report', 'design-final-candidate-02-2-vlad-growth-report'
OUT = pathlib.Path('public') / NAME
STORE = pathlib.Path('storage/app/private/profile-score')
RESEARCH = pathlib.Path('docs/ai-gbp-manager/evidence/assessment-1.4/research-sources.json')
BASE = f'https://dev.greplio.com/{NAME}/'
e = lambda v: html.escape(str(v))
half_up = lambda v: int((v or 0) + 0.5 + 1e-9)
load = lambda f: json.loads((STORE / f).read_text())
tinker = lambda code: json.loads(subprocess.check_output(['php', 'artisan', 'tinker', '--execute', code], text=True))

config = tinker('echo json_encode(["a" => config("profile_assessment"), "s" => config("profile_score"), "ai" => config("profile_assessment_ai"), "checks" => (new App\\Services\\ProfileOptimization\\Score\\Assessment\\ProfileAssessment)->catalogue()]);')
std, score_cfg, ai_cfg, checks = config['a'], config['s'], config['ai'], config['checks']
TYPES = {'handyman': 'Handyman', 'plumber': 'Plumber', 'dental': 'Dental practice', 'restaurant': 'Restaurant', 'retail': 'Retail store', 'hotel': 'Hotel'}
results = {t: load(f'a022-{t}.json') for t in TYPES}
data, previous, ai = results['handyman'], load('vlad.json'), load('a022-ai.json')['tasks']
overall, rows = data['overall'], data['rows']
records = {r['check']: r for r in data['records']}

# The page's fixed wording (headline, three opportunities) rests on these observations.
for check, state in {'phone.website_match': 'FAIL', 'reviews.count': 'PARTIAL', 'identity.no_service_list': 'FAIL', 'services.exists': 'UNKNOWN', 'photos.latest_business_upload': 'UNKNOWN', 'posts.latest': 'UNKNOWN'}.items():
    assert records[check]['state'] == state, (check, records[check]['state'])

LINKS = {
    'reviews': ('#move-reviews', 'See the review plan'), 'contact': ('#move-contact', 'See the contact check'),
    'services': ('#move-services', 'Confirm your services'), 'keywords': ('#move-services', 'Confirm your services'), 'description': ('#move-services', 'Preview a description'),
    'photos': ('photo-evidence.html', 'See the photo evidence'), 'posts': ('posts-evidence.html', 'See the post evidence'), 'products': ('products-evidence.html', 'Why it does not apply'),
}

def score_cell(c):
    band, coverage = c['band'], half_up(c['coverage'])
    if c['status'] == 'not_applicable':
        value, label, width, status = 'Does not apply', '', 0, 'Not counted in the score'
    elif c['score'] is None:
        value, label, width, status, band = 'Needs verification', '', 0, f'{coverage}% of checks verified', score_cfg['unknown_band']
    else:
        value, label, width = f"{c['display']}%", band['label'], c['display']
        status = 'All checks verified' if coverage == 100 else f'{coverage}% of checks verified'
    label = f' <span class="ps-label" style="color:{band["text"]}">{label}</span>' if label else ''
    return (f'<strong class="ps-value" style="color:{band["text"]}">{value}</strong>{label}'
            f'<span class="ps-bar" aria-hidden="true"><i style="width:{width}%;background:{band["color"]}"></i></span><small>{status}</small>')

body = []
for number, row in enumerate(rows, 1):
    link = LINKS.get(row['key'])
    more = f' <a href="{link[0] if link[0].startswith("#") else BASE + link[0]}">{link[1]}</a>' if link else ''
    body.append(f'''            <tr data-category="{row['key']}" data-status="{row['status']}">
              <th scope="row"><span class="ps-num">{number}.</span> {e(row['label'])}</th>
              <td data-label="Optimization score">{score_cell(row)}</td>
              <td data-label="What we found">{e(row['found'])}</td>
              <td data-label="Why it matters to customers">{e(row['why'])}</td>
              <td data-label="Recommended improvement">{e(row['action'])}{more}</td>
            </tr>''')

def once(page, pattern, replacement, flags=re.S):
    page, n = re.subn(pattern, lambda m: replacement, page, count=2, flags=flags)
    assert n == 1, (pattern, n)
    return page

page = pathlib.Path('public', OLD, 'index.html').read_text()
band, shown, cov = overall['band'], overall['display'], half_up(overall['coverage'])
preliminary = overall['status'] == 'preliminary'
page = once(page, r'<div class="ps-ring".*?</span></div>', f'<div class="ps-ring" role="img" aria-label="{shown} percent, {band["label"]}{", preliminary" if preliminary else ""}" style="background:radial-gradient(closest-side,#fff 78%,transparent 80% 100%),conic-gradient({band["color"]} {shown}%,#E5E7EB 0)"><span style="color:{band["text"]}">{shown}%</span></div>')
page = once(page, r'<p class="ps-status".*?</p>\s*<p>Public profile assessment\..*?</p>', f'<p class="ps-status" style="color:{band["text"]}">{shown}% — {band["label"]}{" (preliminary)" if preliminary else ""}</p>\n          <p>Public profile assessment. {"Preliminary: " if preliminary else ""}{cov}% of applicable checks verified.</p>')
page = once(page, r'(?<=<tbody>\n).*?(?=\n          </tbody>\n        </table>\n        <ul class="ps-legend")', '\n'.join(body))

STATE = {'PASS': 'Met', 'PARTIAL': 'Partly met', 'FAIL': 'Not met', 'UNKNOWN': 'Not verified', 'NOT_APPLICABLE': 'Does not apply'}
breakdown = ''.join(
    f'<h4>{e(a["title"])}</h4><ul>' + ''.join(f'<li><strong>{STATE[r["state"]]}</strong> · {e(r["label"])}</li>' for r in data['records'] if r['area'] == k and r['weight'] > 0) + '</ul>'
    for k, a in data['areas'].items() if any(r['area'] == k and r['weight'] > 0 for r in data['records']))
method = f'''<details id="score-method" class="ps-details">
          <summary>How your score is calculated</summary>
          <ul>
            <li>Greplio compares your public profile with a documented checklist (version {std['version']}, awaiting approval).</li>
            <li>Eleven areas have different weights. Areas that do not apply to your business are left out. An area gets a percentage when at least {half_up(score_cfg['category_coverage_minimum'])}% of its checks are verified.</li>
            <li>Information that cannot be seen or confirmed is left out of the score. It is not counted as missing or as met.</li>
            <li>When less than {half_up(score_cfg['overall_coverage_minimum'])}% of checks are verified, the result is marked preliminary.</li>
            <li>This is not a Google score or a ranking prediction. It does not measure calls, visits or customers.</li>
          </ul>
          <details id="score-breakdown">
            <summary>See every check</summary>
            {breakdown}
            <p><a href="{BASE}scoring-specification.html">Full scoring specification</a></p>
          </details>
        </details>'''
page = once(page, r'<details id="score-method" class="ps-details">.*?</details>\s*</details>', method)
page = page.replace(OLD, NAME)

# Evidence pages.
def doc(title, content):
    return f'''<!doctype html><html lang="en-US"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>{e(title)}</title>
<style>body{{font:15px/1.55 system-ui,sans-serif;color:#111827;max-width:1100px;margin:0 auto;padding:20px;overflow-wrap:anywhere}}table{{width:100%;border-collapse:collapse;margin:12px 0 24px;table-layout:fixed}}th,td{{border:1px solid #E5E7EB;padding:8px;text-align:left;vertical-align:top}}th{{background:#F9FAFB}}img{{max-width:100%;border:1px solid #E5E7EB}}a{{color:#6D28D9}}@media(max-width:600px){{table,tbody,tr,td{{display:block;width:auto}}thead{{display:none}}td::before{{content:attr(data-label);display:block;font-weight:600;font-size:12px}}tr{{border:1px solid #D1D5DB;margin-bottom:10px}}}}</style></head>
<body><p><a href="{BASE}index.html">Report</a> · <a href="{BASE}review.html">Review index</a></p><h1>{e(title)}</h1>{content}</body></html>'''

def table(head, lines):
    return '<table><thead><tr>' + ''.join(f'<th>{e(h)}</th>' for h in head) + '</tr></thead><tbody>' + ''.join(
        '<tr>' + ''.join(f'<td data-label="{e(h)}">{v}</td>' for h, v in zip(head, line)) + '</tr>' for line in lines) + '</tbody></table>'

SCOPE = {'PUBLIC_PROVIDER': 'Public listing data', 'PUBLIC_WEBSITE': 'Public website', 'PUBLIC_GOOGLE_PROFILE': 'Public Google profile', 'AI_DERIVED_FROM_VERIFIED_EVIDENCE': 'AI review of verified evidence', 'OWNER_CONFIRMED': 'Owner', 'CONNECTED_GOOGLE': 'Connected profile', None: 'None'}
clean = lambda text: re.sub(r'\s*\(?\b(?:website\.p\d|reviews?\.r\d|listing\.\w+)\b\)?', '', text or '')

def check_rows(area):
    return table(['Check', 'Result', 'What was seen', 'Evidence'], [[e(r['label']), STATE[r['state']] if r['weight'] > 0 or r['state'] == 'NOT_APPLICABLE' else 'Diagnostic only', e(clean(r['explanation'])), SCOPE[r['evidence_scope']]] for r in data['records'] if r['area'] == area])

def drafts(task, note):
    items = ai.get(task, {}).get('items') or []
    return f'<h2>{e(note)}</h2><p>Drafts for the owner to check. Nothing is sent or published.</p>' + table(['Draft', 'Detail', 'Owner must confirm'], [[e(i['title']), e(clean(i['text'])), 'Yes' if i['owner_confirmation'] else 'No'] for i in items]) if items else ''

OUT.mkdir(parents=True, exist_ok=True)
(OUT / 'index.html').write_text(page)
pages = {
    'photo-evidence.html': ('Photo assessment evidence', check_rows('photos') + drafts('photos', 'Suggested photos')),
    'posts-evidence.html': ('Post assessment evidence', '<p>No posts were returned from the public data for this listing. That does not prove the business has never posted.</p>' + check_rows('posts')),
    'services-evidence.html': ('Service assessment evidence', check_rows('services') + drafts('service_opportunities', 'Possible services to confirm')),
    'products-evidence.html': ('Product assessment evidence', '<p>A product list is not expected for a handyman service.</p>' + check_rows('products')),
    'factual-verification.html': ('Factual verification', table(['Fact', 'Observed', 'Limit'], [
        ['Listing', '158 W 72nd St, New York, NY 10023', 'The second address on the website (254 West 98th Street) stays separate; ownership is not assumed.'],
        ['Reviews', '1 public review, 5.0 stars, July 12, 2026, with an owner reply', 'Refreshed December 24, 2026.'],
        ['Posts', 'None returned', 'Does not show that none exist.'],
        ['Services, additional categories, attributes', 'Not returned', 'Unavailable, not missing.'],
        ['Photos', '6 public; 4 viewable', 'No upload dates are available.'],
        ['Phone', 'Listing ends 2054; website shows 646-504-3330', 'The owner decides which is correct.'],
        ['Hours', 'Listing: 24 hours, every day; website: 24-hour emergency service', 'Holiday hours are not visible.']])),
}

areas = std['areas']
monitor = [[e(a['title']), e(a['monitor']['what']), e(a['monitor']['can']), e(a['monitor']['frequency']), e(a['monitor']['draft']), e(a['monitor']['publish']), e(a['monitor']['verify']), e(a['outcome'])] for a in areas.values()]
standard = f'<p>Version {std["version"]}, proposed and not yet approved. These are Greplio measurement weights, not Google ranking weights. Recency and activity targets are Greplio standards, not Google requirements.</p>'
for i, (key, a) in enumerate(areas.items(), 1):
    standard += f'<h2>{i}. {e(a["title"])}</h2><p>{e(a["outcome"])} ' + (f'Counts {a["points"]} points within {e(score_cfg["categories"][a["parent"]]["label"])}.' if a['parent'] else 'Not scored: shown as flags or rules.') + '</p>'
    standard += table(['Share', 'Checks', 'Recommended improvement'], [[f'{c[0]}%', '<br>'.join(e(d.split('|')[0]) for d in c[2].values()), e(c[1])] for c in a['criteria'].values()])
standard += '<h2>Recurring management (planned, not active)</h2>' + table(['Area', 'Monitor', 'Possible today', 'How often', 'Draft', 'Publication', 'Verification', 'Customer outcome'], monitor)
pages['assessment-standard.html'] = ('Business profile assessment standard', standard)
CLASS = {'A': 'Google requirement', 'B': 'Google recommendation', 'C': 'Greplio commercial standard', 'D': 'Evidence rule', 'E': 'AI evaluation', 'F': 'Category rule'}
pages['check-registry.html'] = ('Atomic check registry', f'<p>{len(checks)} checks; {sum(c["scored"] for c in checks.values())} scored.</p>' + table(['Check', 'Meaning', 'Type', 'Rule', 'Scored', 'Needs owner'], [[e(k), e(c['label']), CLASS[c['class']], e(c['rule']), 'Yes' if c['scored'] else 'Diagnostic', 'Yes' if c['owner_required'] else 'No'] for k, c in checks.items()]))
pages['scoring-specification.html'] = ('Scoring specification', f'''<p>Version {std["version"]} (proposed).</p><ul>
<li>States: met = 1, partly met = 0.5, not met = 0, not verified, does not apply. Quantities use a documented continuous share.</li>
<li>Score = 100 × weighted points earned ÷ weighted points assessed. Coverage = 100 × assessed weight ÷ applicable weight.</li>
<li>Not verified leaves the score but stays in coverage. Does not apply leaves both. Only the final number is rounded.</li>
<li>A criterion’s share is divided equally among its applicable checks.</li>
<li>An area needs {half_up(score_cfg["category_coverage_minimum"])}% coverage for a percentage; below {half_up(score_cfg["overall_coverage_minimum"])}% overall the result is preliminary; 80 or more with incomplete coverage reads “Good so far”.</li></ul>''' + table(['Parent area', 'Weight', 'Split'], [[e(c['label']), c['weight'], e(', '.join(f"{a['title']} {a['points']}" for a in areas.values() if a['parent'] == k))] for k, c in score_cfg['categories'].items()])
    + table(['Recency', 'Within days', 'Share earned'], [[kind, d, f'{int(s * 100)}%'] for kind, steps in score_cfg['recency_steps'].items() for d, s in steps.items()]))

pages['source-matrix.html'] = ('Source capability matrix', '<p>What public data returned for six real businesses on December 24, 2026. A blank field is not proof that the profile lacks it.</p>')
collected = {t: load(f'c022-{t}.json') for t in TYPES}
info = {t: (c['info'].get('items') or [{}])[0].get('items', [{}])[0] for t, c in collected.items()}
count = lambda fn: sum(1 for t in TYPES if fn(t))
listed = lambda kind, t: len(((collected[t][kind].get('items') or [{}])[0].get('items')) or [])
matrix = [['Category, address, phone, website', count(lambda t: info[t].get('category')), 'Public and connected', 'Verified at runtime'],
    ['Hours', count(lambda t: info[t].get('work_time')), 'Public and connected', 'Partly available; no holiday hours'],
    ['Description', count(lambda t: info[t].get('description')), 'Public and connected', 'Partly available'],
    ['Additional categories', count(lambda t: info[t].get('additional_categories')), 'Public and connected', 'Partly available'],
    ['Services', count(lambda t: info[t].get('services')), 'Public and connected', 'Partly available'],
    ['Attributes', count(lambda t: info[t].get('attributes')), 'Public and connected', 'Partly available'],
    ['Total photo count', count(lambda t: info[t].get('total_photos')), 'Public', 'Verified at runtime'],
    ['Photo upload dates and categories', 0, 'Connected', 'Documented only'],
    ['Posts', count(lambda t: listed('posts', t)), 'Public sample and connected', 'Partly available'],
    ['Review sample with replies', count(lambda t: listed('reviews', t)), 'Public sample and connected', 'Verified at runtime; newest 50 at most'],
    ['Products', 0, 'Owner or authorized inventory', 'Unavailable publicly'],
    ['Verification and merchant control', 0, 'Connected', 'Documented only (public data shows a claimed flag)'],
    ['Customer interactions', 0, 'Connected', 'Documented only']]
pages['source-matrix.html'] = ('Source capability matrix', pages['source-matrix.html'][1] + table(['Field', 'Businesses with data (of 6)', 'Access', 'Status'], [[e(r[0]), r[1], r[2], e(r[3])] for r in matrix]))

research = json.loads(RESEARCH.read_text())
pages['research-sources.html'] = ('Official research sources', '<p>Read on December 24, 2026.</p>' + table(['Key', 'Page', 'Link'], [[k, e(v['title']), f'<a href="{e(v["url"])}">{e(v["url"])}</a>'] for k, v in research.items() if not k.startswith('P-')]))

cross = [[TYPES[t], f"{r['overall']['display']}%" + (' preliminary' if r['overall']['status'] == 'preliminary' else ''), f"{half_up(r['overall']['coverage'])}%",
          '<br>'.join(f"{e(c['label'])}: {c['display']}% ({half_up(c['coverage'])}% verified)" for c in r['categories'].values() if c['score'] is not None) or 'None']
         for t, r in results.items()]
pages['cross-business.html'] = ('Cross-business validation', '<p>Six real businesses, anonymized. AI review was run for the handyman only, so the others have fewer verified checks. No business reaches 50% coverage from public data, so every overall result is preliminary and should not be compared as a ranking.</p>' + table(['Business type', 'Score', 'Checks verified', 'Areas with a percentage'], cross))

pages['ai-tasks.html'] = ('AI task catalogue', '<p>Each task has its own versioned draft instruction, evidence list and grounding check. AI never sets weights or calculates a score. Results below are for the handyman.</p>' + table(['Task', 'Instruction', 'Checks it may assess', 'This run'], [
    [e(t['title']), e(t['instruction']), e(', '.join(t['checks']) or 'Drafts and explanations only'), e({'success': f"Run: {len(ai[k].get('findings') or [])} findings, {len(ai[k].get('items') or [])} drafts, {len(ai[k].get('rejected') or [])} rejected", 'not_run': 'Not run: ' + ai[k].get('reason', ''), 'failed': 'Failed'}[ai[k]['status']])] for k, t in ai_cfg['tasks'].items()]))

before = {k: c for k, c in previous['categories'].items()}
compare = [['Overall', f"{previous['overall']['display']}% ({half_up(previous['overall']['coverage'])}% verified)", f"{shown}% ({cov}% verified){' preliminary' if preliminary else ''}"]]
cell = lambda c: 'Does not apply' if c['status'] == 'not_applicable' else (f"{c['display']}%" if c['score'] is not None else 'Needs verification')
compare += [[e(c['label']), cell(before[k]), cell(c)] for k, c in data['categories'].items()]
shot = lambda n: f'<a href="{BASE}screenshots/{n}.png"><img src="{BASE}screenshots/{n}.png" alt="{n}" loading="lazy"></a>'
index_links = [('Live report', BASE + 'index.html'), ('Previous version (02.1)', f'https://dev.greplio.com/{OLD}/index.html')] + [(pages[f][0], BASE + f) for f in pages] + [('Browser QA results', BASE + 'qa.json')] + [(f'Screenshot {n}', f'{BASE}screenshots/{n}.png') for n in ['1440', '1440-full', '768', '390', '390-full', '320', 'hero-1440', 'score-table-1440']]
pages['review.html'] = ('FINAL-CANDIDATE-02.2 review index', '<p>Awaiting independent review and owner approval. Not accepted.</p><h2>What changed for the customer</h2>' + table(['Area', 'Before (standard 1.3)', 'After (standard 1.4)'], compare)
    + '<p>The design is unchanged. Scores moved because the standard changed and asks for more evidence, not because the business changed.</p><h2>Links</h2><ul>' + ''.join(f'<li>{e(a)}: <a href="{u}">{u}</a></li>' for a, u in index_links) + '</ul><h2>Screenshots</h2>' + shot('1440') + shot('390'))

for name, (title, content) in pages.items():
    (OUT / name).write_text(doc(title, content))

# Repository standard: provider detail stays out of public pages.
md = lambda head, lines: '\n'.join(['| ' + ' | '.join(head) + ' |', '|' + '---|' * len(head)] + ['| ' + ' | '.join(str(v).replace('|', '/') for v in line) + ' |' for line in lines])
standard_md = f'''# Business Profile Assessment Standard {std['version']} (PROPOSED, not accepted)

Generated by `scripts/build-design-final-candidate-02-2.py` from `config/profile_assessment.php`. Edit the config, not this file.
Accepted production behavior is unchanged; 1.3 and 1.4 are both proposals. These are not Google ranking weights.

## Architecture
`ProfileObservationCollector` (evidence to observations) → `ProfileAssessment` (deterministic states, weights, areas, priorities) → `ProfileScoreEngine` (score and coverage) → `ProfileAssessmentPresentation` (five columns). Run: `php artisan profile-score:assess {{report}}`. Nothing is written to reports and nothing is published.

## Evidence semantics
Statuses: observed, verified_absent, unavailable, provider_error, conflict, not_applicable. Only `verified_absent` or an observed negative value can fail a check. Null or empty is UNKNOWN. Owner-required checks ignore public and website evidence. Scopes: PUBLIC_PROVIDER, PUBLIC_WEBSITE, PUBLIC_GOOGLE_PROFILE, CONNECTED_GOOGLE, OWNER_CONFIRMED, COMPETITOR_BENCHMARK, AI_DERIVED_FROM_VERIFIED_EVIDENCE, HISTORICAL_SNAPSHOT. Each record keeps assessment ID, version, business, place ID, CID, location, area, check, applicability, source, reference, observed date, scope, value, expected, benchmark, state, confidence, explanation, improvement, owner-confirmation flag, capability and publication status. Records are JSON output, not yet database rows.

## Scoring
score = 100 × earned / assessed weight; coverage = 100 × assessed / applicable weight. Criterion share is split equally among applicable checks. Area coverage minimum {score_cfg['category_coverage_minimum']}%; overall below {score_cfg['overall_coverage_minimum']}% is preliminary. Priorities: points lost × customer value / effort, verified deficiencies only; integrity flags are listed separately and do not deduct twice.

Known overlap: the service-list name fails two identity naming checks (`no_keywords`, `no_service_list`) from one observation, inside the 2-point identity area.

## Areas, criteria and checks
'''
for i, (key, a) in enumerate(areas.items(), 1):
    standard_md += f"\n### {i}. {a['title']} (`{key}`, {a['points']} points{' in ' + a['parent'] if a['parent'] else ', not scored'})\n{a['outcome']}\n\n" + md(['Share', 'Check', 'Class', 'Rule', 'Sources'], [[f'{c[0]}%', f'{key}.{k} - {d.split("|")[0]}', CLASS[d.split('|')[2]], d.split('|')[1], d.split('|')[3]] for c in a['criteria'].values() for k, d in c[2].items()]) + '\n'
standard_md += '\n## Category-capability registry\n' + md(['Type', 'Category words', 'Features'], [[k, ', '.join(v['words']), ', '.join(v['features'])] for k, v in std['verticals'].items()])
standard_md += '\n\n## Source capability matrix\n' + md(['Field', 'Of 6 with data', 'Access', 'Status'], matrix) + '''

Providers and endpoints: DataForSEO `my_business_info/live` (listing fields; place_id or cid; null does not mean absent), `my_business_updates/task_post` (posts with dates and links; empty does not mean none; newest 20 requested), `google/reviews/task_post` (newest 50; `timestamp`, `owner_answer`, `owner_timestamp`; an edited reply date can predate the review and is then ignored), Google Places details (up to 10 photos with author attribution, no dates). Google Business Profile APIs (information, reviews, media, local posts, place actions, verification, performance) are documented only here: none was run against a connected merchant. Media items can carry a 1970-01-01 placeholder time, which is rejected. Discontinued and not used: Q&A API, Business Messages, Business Calls API, healthcare-specific endpoints, local post insights. Provider responses and costs are kept in private storage.

## AI task catalogue (version ''' + ai_cfg['version'] + ''')
Feature `profile_optimisation`, inactive draft prompts `profile_assessment_{task}`. Output schema: findings (check, state, evidence refs, explanation, confidence, owner confirmation) and items (title, text, evidence refs, owner confirmation). Validation drops uncited, low-confidence, supplier-naming, promise, false-confirmation and unsupported-figure output. Tests: `tests/Unit/ProfileAssessmentTest.php`. AI fills only checks that have no other evidence.

''' + md(['Task', 'Instruction', 'Checks', 'Evidence'], [[k, t['instruction'], ', '.join(t['checks']) or '-', ', '.join(t['evidence'])] for k, t in ai_cfg['tasks'].items()])
standard_md += '\n\n## Customer terminology\nMet, Partly met, Not met, Not verified, Does not apply, Needs verification, Good so far, preliminary. No supplier, model, prompt or cost wording in customer pages.\n\n## Recurring management (planned, not active)\n' + md(['Area', 'Monitor', 'Possible today', 'Frequency', 'Draft', 'Publication', 'Verification'], [r[:7] for r in monitor])
standard_md += '\n\n## Monthly measurement\nKept separate: (A) profile score and completed work under one standard version, (B) same-scope 10×10 Maps grids, (C) authorized Google Performance counts (impressions are not unique customers; call clicks are not answered calls). Newly available evidence is reported as such, not as improvement.\n'
standard_md += '\n## Cross-business results\n' + md(['Type', 'Score', 'Verified', 'Areas with a percentage'], [[r[0], r[1], r[2], r[3].replace('<br>', '; ')] for r in cross])
standard_md += '\n\n## Version history\n1.0-1.2: see PROFILE-OPTIMIZATION-SCORE.md. 1.3: services and products split; photo and post evidence. 1.4 (this proposal): 19 areas, atomic checks, parent weights unchanged, contact and actions subdivided, 20 AI tasks.\n\n## Test coverage\nData-driven over every scored check: met, not met, missing, null, empty, unavailable, provider error, conflict, not applicable, website versus owner evidence. Plus boundaries, denominators, recency steps, placeholder dates, review-sample and reply rules, applicability, name rules and AI grounding. Not covered: a historical-versus-current comparison, and atomic checks that no collector can yet observe are tested on the evaluator only.\n\n## Official sources (read 2026-12-24)\n' + md(['Key', 'Title', 'URL'], [[k, v['title'], v['url']] for k, v in research.items()]) + '\n'
pathlib.Path('docs/ai-gbp-manager/BUSINESS-PROFILE-ASSESSMENT-STANDARD.md').write_text(standard_md)
print(shown, cov, preliminary, len(checks), len(pages) + 1)
