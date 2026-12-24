#!/usr/bin/env python3
"""FINAL-CANDIDATE-02: FINAL-CANDIDATE-01 with the Profile Optimization Score in Section 1.

Reads the preserved candidate (never written), the retained evaluation JSON and
the scoring configuration. Run with: python3 -I scripts/build-design-final-candidate-02.py
"""
import html, json, pathlib, re, subprocess

SRC = pathlib.Path('public/design-final-candidate-01-vlad-growth-report/index.html')
OUT = pathlib.Path('public/design-final-candidate-02-vlad-growth-report')
STORE = pathlib.Path('storage/app/private/profile-score')
e = html.escape

config = json.loads(subprocess.check_output(['php', 'artisan', 'tinker', '--execute', 'echo json_encode(config("profile_score"));'], text=True))
data = json.loads((STORE / 'vlad.json').read_text())
# Public evidence only; contact e-mail addresses are removed before publishing.
redact = lambda s: re.sub(r'[\w.+-]+@[\w-]+\.[\w.]+', '[email removed]', s)
data = json.loads(redact(json.dumps(data)))
coverage = json.loads((STORE / 'coverage.json').read_text())
records = {f"{r['category_id']}.{r['check_id']}": r for r in data['records']}
categories = data['categories']
overall = data['overall']
for c in categories.values():
    c.pop('provisional_internal', None)
overall.pop('provisional_internal', None)
half_up = lambda v: int(v + 0.5 + 1e-9)

assert overall['status'] == 'scored', 'Section 1 copy is written for a scored state'
# The hand-written findings below are only valid for these states.
for check, state in {'contact.consistency': 'FAIL', 'categories.primary_accurate': 'PASS', 'description.offerings': 'PARTIAL',
                     'description.accuracy_compliance': 'PARTIAL', 'keywords.natural_language': 'FAIL', 'keywords.website_relevance': 'PARTIAL',
                     'hours.consistency': 'PARTIAL', 'reviews.response_coverage': 'PASS', 'photos.exists': 'PASS', 'services.exists': 'UNKNOWN'}.items():
    assert records[check]['state'] == state, (check, records[check]['state'])
median = records['reviews.count']['explanation']
assert '58.5' in median and '12 comparable' in median

FINDINGS = {
    'categories': ('Your primary category, Handyman, matches your business. I could not see any additional categories.', 'Confirm your additional categories so I can check them.', None),
    'services': ('Google’s public data does not show me your service list, so I cannot say whether it is missing.', 'Confirm the jobs you offer. Your website mentions plumbing, electrical, carpentry and more.', '#move-services'),
    'keywords': ('Your website mentions handyman work and NYC, but services get only brief mentions and page titles read like lists of keywords.', 'Describe each confirmed main service naturally on your website.', None),
    'description': ('Your description calls you the best handyman in NYC but does not name the jobs you do.', 'Use a plain description that names your confirmed services.', '#move-services'),
    'contact': ('Your Google listing shows a phone number ending 2054. Your website shows one ending 3330.', 'Confirm which number customers should use, then make both match.', '#move-contact'),
    'hours': ('Your listing shows open 24 hours every day. Your website offers 24-hour emergency service but no weekly hours.', 'Confirm your real hours, including holidays.', None),
    'reviews': ('You have 1 public review (5.0 stars), with a short reply. Twelve comparable listings have a median of 58.5 reviews. Yours was 164 days old when checked.', 'Ask every recent customer for an honest review, with no incentives.', '#move-reviews'),
    'photos': ('Your listing shows 6 photos. I have not reviewed what they show.', 'Check that they include real completed jobs, without customers’ personal details.', None),
    'posts': ('I did not observe public posts. That does not prove there are none.', 'Confirm whether you publish updates.', None),
    'actions': ('Customers can call you or visit your website. I could not see your profile attributes.', 'Confirm which attributes are true for your business.', None),
}
LINK_LABEL = {'#move-services': 'Review your services', '#move-contact': 'See the contact check', '#move-reviews': 'See the review plan'}

def bar(score, color):
    width = 0 if score is None else half_up(score)
    return f'<span class="ps-bar" aria-hidden="true"><i style="width:{width}%;background:{color}"></i></span>'

def score_cell(c):
    band = c['band']
    if c['score'] is None:
        label = 'Not assessed' if c['status'] == 'not_assessed' else 'Not enough evidence'
        main = f'<strong class="ps-value" style="color:{band["text"]}">{label}</strong>'
    else:
        main = f'<strong class="ps-value" style="color:{band["text"]}">{c["display"]}%</strong> <span class="ps-label" style="color:{band["text"]}">{band["label"]}</span>'
    return f'{main}{bar(c["score"], band["color"])}<small>{half_up(c["coverage"])}% of checks verified</small>'

rows = []
for key, c in categories.items():
    found, action, link = FINDINGS[key]
    more = f' <a href="{link}">{LINK_LABEL[link]}</a>' if link else ''
    rows.append(f'''            <tr data-category="{key}" data-status="{c['status']}">
              <th scope="row">{e(c['label'])}</th>
              <td data-label="Score">{score_cell(c)}</td>
              <td data-label="What I found">{e(found)}</td>
              <td data-label="Why it matters">{e(c['why'])}</td>
              <td data-label="Recommended improvement">{e(action)}{more}</td>
            </tr>''')

STATE = {'PASS': 'Met', 'PARTIAL': 'Partly met', 'FAIL': 'Not met', 'UNKNOWN': 'Not verified', 'NOT_APPLICABLE': 'Does not apply'}
breakdown = []
for key, c in categories.items():
    items = ''.join(f'<li><strong>{STATE[r["state"]]}</strong> · {e(config["categories"][key]["checks"][r["check_id"]]["pass"])} <span>({r["weight"]}% of this category) {e(r["explanation"])}</span></li>'
                    for r in data['records'] if r['category_id'] == key)
    breakdown.append(f'<h4>{e(c["label"])} · weight {c["weight"]}</h4><ul>{items}</ul>')

cov = half_up(overall['coverage'])
flag_links = {'contact_conflict': ' <a href="#move-contact">See the contact check</a>', 'unresolved_listing': ' <a href="#move-contact">See the contact check</a>'}
flags = ''.join(f'<li><strong>{e(f["title"])}.</strong> {e(f["detail"])}{flag_links.get(f["key"], "")}</li>' for f in data['flags'])

score_block = f'''
      <div class="card ps-overall" id="profile-score" aria-labelledby="ps-title">
        <div class="ps-ring" role="img" aria-label="Overall score {overall['display']} percent, {overall['band']['label']}, based on {cov} percent of the checklist" style="border:0;background:radial-gradient(closest-side,#fff 78%,transparent 80% 100%),conic-gradient({overall['band']['color']} {overall['display']}%,#E5E7EB 0)"><span style="color:{overall['band']['text']}">{overall['display']}%</span></div>
        <div>
          <h2 id="ps-title">Greplio Profile Optimization Score</h2>
          <p class="ps-status" style="color:{overall['band']['text']}">Your profile is {overall['display']}% optimized. {overall['band']['label']}.</p>
          <p>This score covers the {cov}% of my checklist that I could verify.</p>
          <p>Your service list, posts and photo content are not included, so it may go up or down once you confirm them or connect your Google profile.</p>
        </div>
      </div>

      <div class="ps-flags">
        <h2>Check these first</h2>
        <ul>{flags}</ul>
      </div>

      <div class="card ps-table-card">
        <h2 id="ps-table-title">Your profile, area by area</h2>
        <table class="ps-table" aria-labelledby="ps-table-title">
          <thead><tr><th scope="col">Evaluated element</th><th scope="col">Optimization score</th><th scope="col">What I found</th><th scope="col">Why it matters to customers</th><th scope="col">Recommended improvement</th></tr></thead>
          <tbody>
{chr(10).join(rows)}
          </tbody>
        </table>
        <ul class="ps-legend" aria-label="Score colours">{''.join(f'<li><i style="background:{b["color"]}"></i>{rng} {b["label"]}</li>' for b, rng in zip(config['bands'], ['90–100%', '80–89%', '70–79%', '60–69%', '0–59%']))}<li><i style="background:{config['unknown_band']['color']}"></i>Not assessed</li></ul>
        <details id="score-prepared" class="ps-details">
          <summary>Drafts I prepared for reviews and photos</summary>
          <p>These are standard drafts for you to check. Nothing is sent or published.</p>
          <h4>Review request, for every customer, with no incentive</h4>
          <p>{e(data['prepared']['review_request'])}</p>
          <h4>Photo checklist</h4>
          <ul>{''.join(f'<li>{e(item)}</li>' for item in data['prepared']['photo_checklist'])}</ul>
        </details>
        <details id="score-method" class="ps-details">
          <summary>How your score is calculated</summary>
          <ul>
            <li>I compare your profile with a documented checklist (version {config['version']}, awaiting approval).</li>
            <li>Areas have different weights. An area gets a percentage when at least {half_up(config['category_coverage_minimum'])}% of its checks can be verified.</li>
            <li>Information I cannot see is left out. It is never counted as missing.</li>
            <li>The overall score uses every check I could verify, including areas with too little evidence for their own percentage.</li>
            <li>This is Greplio’s own standard. It is not a Google ranking score and does not predict calls, customers or revenue.</li>
            <li>Google Maps positions below are measured separately and are not part of this score.</li>
          </ul>
          <details id="score-breakdown">
            <summary>See every check</summary>
            {''.join(breakdown)}
            <p><a href="scoring-specification.html">Full scoring specification and formulas</a></p>
          </details>
        </details>
      </div>
'''

CSS = '''<style id="profile-score-css">
.ps-overall { display: flex; gap: 18px; align-items: flex-start; margin-top: 18px; padding: 18px; }
.ps-overall h2, .ps-table-card h2, .ps-flags h2 { margin: 0 0 6px; font-size: 19px; line-height: 1.3; }
.ps-overall p { margin: 0 0 6px; font-size: 15px; }
.ps-status { font-weight: 700; }
.ps-ring { flex: 0 0 auto; width: 96px; height: 96px; box-sizing: border-box; border-radius: 50%; border: 10px solid #9CA3AF; display: flex; align-items: center; justify-content: center; font-size: 26px; font-weight: 800; }
.ps-flags { margin-top: 14px; padding: 14px 16px; border: 1px solid #FCD34D; border-radius: 16px; background: #FFFBEB; }
.ps-flags ul { margin: 0; padding-left: 18px; font-size: 14.5px; }
.ps-flags li + li { margin-top: 6px; }
.ps-table-card { margin-top: 14px; padding: 16px; }
.ps-table { width: 100%; border-collapse: collapse; font-size: 14px; line-height: 1.45; }
.ps-table th, .ps-table td { padding: 12px 10px; border-top: 1px solid var(--line); text-align: left; vertical-align: top; }
.ps-table thead th { font-size: 12px; color: var(--ink-soft); }
.ps-table tbody th { width: 15%; }
.ps-table td:nth-of-type(1) { width: 17%; }
.ps-value { font-size: 18px; }
.ps-label { display: block; font-weight: 700; font-size: 12.5px; }
.ps-bar { display: block; height: 8px; margin: 6px 0 4px; border-radius: 99px; background: #E5E7EB; overflow: hidden; }
.ps-bar i { display: block; height: 100%; }
.ps-table small { color: var(--ink-soft); }
.ps-legend { display: flex; flex-wrap: wrap; gap: 6px 14px; margin: 10px 0; padding: 0; list-style: none; font-size: 12.5px; }
.ps-legend i { display: inline-block; width: 11px; height: 11px; margin-right: 5px; border-radius: 3px; }
.ps-details summary { min-height: 44px; padding: 10px 0; cursor: pointer; font-weight: 700; color: var(--purple-700); }
.ps-details ul { padding-left: 18px; font-size: 14px; }
.ps-details h4 { margin: 14px 0 4px; }
.ps-details li span { color: var(--ink-soft); }
.hero-actions.ps-end { margin-top: 16px; }
@media (max-width: 860px) {
  .ps-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
  .ps-table, .ps-table tbody, .ps-table tr, .ps-table th, .ps-table td { display: block; width: auto !important; }
  .ps-table tr { margin-top: 12px; padding: 12px; border: 1px solid var(--line); border-radius: 14px; }
  .ps-table th, .ps-table td { padding: 4px 0; border: 0; }
  .ps-table tbody th { font-size: 16px; }
  .ps-table td::before { content: attr(data-label); display: block; font-size: 12px; font-weight: 700; color: var(--ink-soft); }
}
@media (max-width: 420px) { .ps-overall { flex-direction: column; } }
</style>
'''

source = SRC.read_text()
start, end = source.index('<section class="hero"'), source.index('<section id="be-discovered"')
hero = source[start:end]

def swap(old, new):
    global hero
    assert hero.count(old) == 1, old[:60]
    hero = hero.replace(old, new)

hero, n = re.subn(r'        <div class="listing-check".*?\n        </div>\n(?=        <p class="kicker">)', '', hero, flags=re.S)
assert n == 1
swap('<div class="card opening-panel">', score_block + '\n      <div class="card opening-panel">')
swap('      </nav>\n', '      </nav>\n      <div class="hero-actions ps-end"><a class="btn btn-primary" href="#growth-actions">Show me my 3 growth opportunities</a></div>\n')
page = source[:start] + hero + source[end:]
assert page.count('</head>') == 1
page = page.replace('</head>', CSS + '</head>').replace('design-final-candidate-01-vlad-growth-report', 'design-final-candidate-02-vlad-growth-report')

OUT.mkdir(exist_ok=True)
(OUT / 'index.html').write_text(page)
(OUT / 'previous.html').write_text(source)
(OUT / 'scoring-evidence.json').write_text(json.dumps(data, indent=2, ensure_ascii=False))
(OUT / 'coverage-across-listings.json').write_text(json.dumps(coverage, indent=2))

SOURCES = {
    'G-STRENGTH': ('Google: Profile Strength', 'https://support.google.com/business/answer/15691556', 'Description, hours, contact information, photos, videos and posts are items Google suggests completing.'),
    'G-RANK': ('Google: local ranking guidance', 'https://support.google.com/business/answer/7091', 'Relevance, distance and prominence; complete and accurate information, hours, attributes, review replies, photos. Publishes no weights.'),
    'G-GUIDE': ('Google: representation guidelines', 'https://support.google.com/business/answer/3038177', 'Real-world business name, category use, address and service-area rules, phone and website, description restrictions.'),
    'G-CAT': ('Google: business categories', 'https://support.google.com/business/answer/7249669', 'Specific primary category; a few additional categories, not one per service.'),
    'G-INFO': ('Google: profile information', 'https://support.google.com/business/answer/3039617', 'Category, hours, special hours, phone, website, description content and 750-character limit.'),
    'G-SERV': ('Google: services', 'https://support.google.com/business/answer/9455399', 'Service lists and descriptions where the category supports them; no prices or phone numbers in custom service names.'),
    'G-PHOTO': ('Google: photos and videos', 'https://support.google.com/business/answer/6103862', 'Exterior, product and service imagery, logo and cover; in focus, well lit, represents reality.'),
    'G-BIZPHOTO': ('Google: business-specific photos', 'https://support.google.com/business/answer/6123536', 'Photo types that suit the kind of business.'),
    'G-POST': ('Google: posts', 'https://support.google.com/business/answer/7342169', 'Updates, offers and events; older posts are archived after six months. States no posting frequency.'),
    'G-REV': ('Google: review best practices', 'https://support.google.com/business/answer/3474122', 'Reply professionally and personally; no incentives; protect privacy.'),
    'BL-SCORE': ('BrightLocal: Location Score', 'https://help.brightlocal.com/hc/en-us/articles/34794676172050-How-is-the-Location-Score-calculated', 'Separates foundations from visibility; reviews include recency and replies.'),
    'BL-AUDIT': ('BrightLocal: Local Search Audit', 'https://help.brightlocal.com/hc/en-us/articles/7220569813266-How-do-you-work-out-that-a-section-is-Good-OK-or-Poor-in-a-Local-Search-Audit-report', 'Compares review count with competitors; thresholds per section.'),
    'LOCALO': ('Localo: Audit (comparison only)', 'https://docs.localo.com/en/articles/12115771-what-is-audit-in-localo', '0–100% audit from 18 automated checks with prioritized recommendations.'),
    'PAIGE': ('Paige: optimization page (comparison only)', 'https://www.merchynt.com/paige/google-business-profile-optimization', 'Score with prepared fixes for description, services, attributes and links. The help article in the brief returned 404, so this product page was used.'),
    'GR': ('Greplio standard', None, 'Greplio product decision. No external authority.'),
}
BASIS = {'google_requirement': 'Google requirement (policy)', 'google_recommendation': 'Google recommendation', 'conversion_practice': 'Customer conversion practice', 'competitor_benchmark': 'Competitor-relative benchmark', 'greplio_standard': 'Greplio standard', 'ai_assessment': 'AI-assisted assessment against a written rubric'}

def doc(title, body):
    return f'<!doctype html><html lang="en-US"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>{e(title)}</title><style>body{{font:15px/1.5 system-ui,sans-serif;max-width:1100px;margin:24px auto;padding:0 16px;color:#171226}}table{{border-collapse:collapse;width:100%;margin:10px 0 24px;display:block;overflow-x:auto}}td,th{{border:1px solid #e7e1f1;padding:6px 8px;text-align:left;vertical-align:top}}code{{background:#f2eef8;padding:1px 4px}}a{{color:#4f1ca3}}</style></head><body><h1>{e(title)}</h1>{body}</body></html>'

def table(head, body_rows):
    return '<table><tr>' + ''.join(f'<th>{h}</th>' for h in head) + '</tr>' + ''.join('<tr>' + ''.join(f'<td>{c}</td>' for c in r) + '</tr>' for r in body_rows) + '</table>'

f = config['formulas']
spec = f'''<p>Standard version <strong>{config['version']}</strong>, status <strong>{config['status']}</strong>: not wired into any live report until the owner approves it. Single source of truth: <code>config/profile_score.php</code>. Greplio’s own standard; these are <strong>not</strong> Google ranking weights.</p>
<h2>Weights</h2>{table(['Category', 'Weight'], [[e(c['label']), c['weight']] for c in config['categories'].values()])}
<h2>States and formulas</h2><ul>
<li>PASS 100%, PARTIAL 50%, FAIL 0% of a check’s points. UNKNOWN leaves the score and lowers coverage. NOT_APPLICABLE leaves both.</li>
<li>Category score = 100 × Σ(check weight × ratio) / Σ(assessed check weight). Category coverage = assessed / applicable. Below {half_up(config['category_coverage_minimum'])}% no percentage is shown.</li>
<li>Overall = 100 × earned weighted points / assessed applicable weight, from unrounded atomic checks (category weight × check share). Overall coverage = assessed / applicable. Version 1.1 applies no overall coverage minimum: the score is always shown with its coverage. An unidentified listing or nothing verified gives no score.</li>
<li>Rounding: half up, for display only. Colour bands apply to the displayed integer: 89.5 shows 90 (Excellent); 89.49 shows 89 (Good).</li>
<li>Review count ratio = min(1, reviews / median). Median needs at least {f['review_count_min_competitors']} independent, same-category listings with relevance ≥ {f['competitor_min_relevance']} within {half_up(f['competitor_max_distance_km'])} km.</li>
<li>Rating: adjusted = (n × rating + {f['rating_prior_weight']} × {f['rating_prior_mean']}) / (n + {f['rating_prior_weight']}); ratio = (adjusted − {f['rating_floor']}) / (5 − {f['rating_floor']}).</li>
<li>Recency: PASS ≤ {f['recency_pass_days']} days, PARTIAL ≤ {f['recency_partial_days']} days, otherwise FAIL.</li>
<li>Response coverage = accessible reviews with a reply / accessible reviews, labelled sample or complete.</li>
<li>Service coverage = confirmed offerings listed / confirmed offerings. Website-only services never count until confirmed.</li></ul>
<h2>Applicability and evidence rules</h2><ul>
<li>Booking or ordering is expected only for: {', '.join(config['applicability']['booking_categories'])}. Regular hours do not apply to: {', '.join(config['applicability']['no_regular_hours_categories'])}.</li>
<li>Public source: empty or null services, additional categories, attributes, links and posts are UNKNOWN. The provider does not distinguish them from empty.</li>
<li>Connected profile: an empty list is a verified empty value; null is UNKNOWN.</li>
<li>Service-area businesses with a hidden address are not penalized. Booking is not required where the category does not need it.</li>
<li>Integrity flags (name policy, contact conflict, unresolved listing) sit beside the score and deduct nothing.</li></ul>
<h2>AI responsibilities</h2><p>AI checks use DeepSeek Flash through the Admin AI Brain (draft prompt <code>profile_score_assessment</code>, not activated). The model returns a state, evidence references, a sentence, confidence and whether the owner must confirm. It never sees weights or produces a percentage. Missing or invented references and low confidence become UNKNOWN.</p>
<h2>Prioritization</h2><p>Integrity flags first; then scored categories below 90 ordered by points at stake × customer value ÷ effort; then unassessed categories as questions. Values are Greplio judgement in the configuration and never change a score.</p>
<h2>Future monthly comparison (not implemented)</h2><p>Compare only records with the same standard version and evidence scope. Each record keeps version, scope, benchmark sample and observation date so changes from new evidence, benchmarks or rules can be told apart from real profile improvements.</p>
<p><a href="research-matrix.html">Source-to-rule matrix</a> · <a href="vlad-breakdown.html">Vlad breakdown</a></p>'''
(OUT / 'scoring-specification.html').write_text(doc('Greplio Profile Optimization Score: specification', spec))

matrix = '<h2>Sources</h2>' + table(['Key', 'Source', 'What it supports'], [[k, f'<a href="{u}">{e(n)}</a>' if u else e(n), e(s)] for k, (n, u, s) in SOURCES.items()])
matrix += '<h2>Rules</h2><p>No source gives these percentages. All weights and thresholds are Greplio decisions; a cited source supports why the check exists.</p>'
matrix += table(['Check', 'Weight', 'Basis', 'Sources', 'PASS', 'PARTIAL', 'FAIL'], [[f'{e(c["label"])}<br><code>{ck}.{k}</code>', d['weight'], BASIS[d['basis']], ', '.join(d['sources']), e(d['pass']), e(d['partial'] or '—'), e(d['fail'])] for ck, c in config['categories'].items() for k, d in c['checks'].items()])
(OUT / 'research-matrix.html').write_text(doc('Source-to-rule research matrix', matrix))

o = overall
body = f'''<p>Report <code>{data['report_id']}</code>, listing <code>{data['listing_id']}</code>, public evidence observed {e(data['evidence_observed_at'])}. Standard {data['standard_version']} (proposed).</p>
<h2>Result: {o['display']}% ({o['band']['label']})</h2><p>{o['earned_points']:.3f} earned / {o['assessed_weight']:.2f} assessed points = {o['score']:.2f}. Coverage: {o['coverage']:.2f}% of {half_up(o['applicable_weight'])} applicable points. The rest is not verified and not counted.</p>
<h2>Evidence coverage by category</h2>''' + table(['Category', 'Weight', 'Status', 'Score', 'Coverage'], [[e(c['label']), c['weight'], c['status'], '—' if c['score'] is None else f"{c['display']}% ({c['score']:.2f})", f"{c['coverage']:.1f}%"] for c in categories.values()])
body += '<h2>Every check</h2>' + table(['Check', 'State', 'Points', 'Explanation', 'Evidence', 'Owner confirmation'], [[f"<code>{k}</code>", r['state'], '—' if r['earned_points'] is None else f"{r['earned_points']:.2f} / {r['maximum_assessed_points']}", e(r['explanation']), e(', '.join(r['source_evidence'])), 'yes' if r['owner_confirmation_required'] else ''] for k, r in records.items()])
body += '<h2>Review-count benchmark</h2>' + table(['Listing', 'Reviews', 'km'], [[e(p['name']), p['review_count'], p['km']] for p in data['competitor_benchmark']])
body += '<h2>Priority order</h2><ol>' + ''.join(f"<li>{p['type']}: {p['category']}</li>" for p in data['priorities']) + '</ol>'
body += f"<h2>Threshold check across retained public listings</h2><p>{coverage['listings']} listings; achievable coverage {coverage['min']}% to {coverage['max']}% even if every AI check were assessable. <strong>{coverage['at_or_above_80']}</strong> reach 80%, the reason version 1.1 applies no minimum. <a href=\"coverage-across-listings.json\">Data</a></p>"
a = data['ai_execution']
body += f"<h2>AI execution</h2><p>{a['provider']} / {a['model']}, execution {a['execution_id']}, prompt {a['prompt_id']} v{a['prompt_version']} ({a['prompt_status']}), {a['input_tokens']} input and {a['output_tokens']} output tokens, estimated ${a['estimated_cost_usd']}. Inputs and raw output: <a href=\"scoring-evidence.json\">scoring-evidence.json</a>.</p>"
(OUT / 'vlad-breakdown.html').write_text(doc('Vlad Can Fix Anything NYC: scoring breakdown', body))
print('built', len(page), 'characters')
