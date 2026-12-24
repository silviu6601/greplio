#!/usr/bin/env python3
"""FINAL-CANDIDATE-02.3.1: factual accuracy and commercial relevance, six businesses.

Vlad keeps the approved 02.2 page: only the score, the table and statements that had gone stale change.
The other five reports are composed from the same style sheet, script and components.
Run: python3 -I scripts/build-design-final-candidate-02-3-1.py (after scripts/assess-design-candidate.php)
"""
import datetime, html, json, pathlib, re, subprocess, urllib.parse

OLD, NAME = 'design-final-candidate-02-2-vlad-growth-report', 'design-final-candidate-02-3-1'
OUT = pathlib.Path('public') / NAME
STORE = pathlib.Path('storage/app/private/profile-score')
BASE = f'https://dev.greplio.com/{NAME}/'
TYPES = {'handyman': 'Handyman (Vlad)', 'plumber': 'Plumber', 'dental': 'Dental practice', 'restaurant': 'Restaurant', 'retail': 'Retail store', 'hotel': 'Hotel'}
FILES = {t: 'index.html' if t == 'handyman' else f'{t}.html' for t in TYPES}

e = lambda v: html.escape(str(v), quote=True)
up = lambda v: int((v or 0) + 0.5 + 1e-9)
load = lambda f: json.loads((STORE / f).read_text())
tinker = lambda code: json.loads(subprocess.check_output(['php', 'artisan', 'tinker', '--execute', code], text=True))


def day(value):
    d = datetime.datetime.fromisoformat(value.replace('Z', '+00:00')) if value else None
    return f'{d:%B} {d.day}, {d.year}' if d else 'date not recorded'


cfg = tinker('echo json_encode(["a" => config("profile_assessment"), "s" => config("profile_score"), "ai" => config("profile_assessment_ai"), "checks" => (new App\\Services\\ProfileOptimization\\Score\\Assessment\\ProfileAssessment)->catalogue()]);')
reports = tinker('''$o=[]; foreach(["handyman"=>668,"plumber"=>659,"dental"=>629,"restaurant"=>660,"retail"=>614,"hotel"=>615] as $t=>$id){$r=App\\Models\\ProspectReport::find($id); $f=app(App\\Services\\ProfileOptimization\\Score\\ProfileScoreEvidence::class)->factsFromReport($r); $o[$t]=["name"=>$r->business_name,"address"=>$f["address"],"phone"=>$f["phone"]??null,"website"=>$f["website"]??null,"place_id"=>$r->place_id,"rating"=>data_get($r->business_snapshot,"rating"),"reviews"=>data_get($r->business_snapshot,"review_count"),"website_observed"=>data_get($r->website_evidence,"pages.0.observed_at"),"ranked"=>data_get($r->search_visibility,"queries.0.observed_at")];} echo json_encode($o);''')
std, checks = cfg['a'], cfg['checks']
R = {t: load(f'r0231-{t}.json') for t in TYPES}
AI = {t: load(f'ai0231-{t}.json')['tasks'] for t in TYPES}
C = {t: load(f'c022-{t}.json') for t in TYPES}
WEB = load('web023.json')
GRID = {t: load(f'grid023-{t}.json') for t in TYPES if t != 'handyman'}
for t in TYPES:
    assert [r['key'] for r in R[t]['rows']] == std['order'], t

template = pathlib.Path('public', OLD, 'index.html').read_text()


def once(page, pattern, replacement):
    page, n = re.subn(pattern, lambda m: replacement, page, flags=re.S)
    assert n == 1, (pattern[:80], n)
    return page


def clean(text):
    return re.sub(r'\s*\(?\b(?:website\.p\d|reviews?\.r\d|posts\.p\d|listing\.\w+|findings\.list|flags\.list|search\.keywords|features\.list)\b,?\)?', '', text or '').strip()


# ---------- shared blocks ----------
ANCHOR = {'reviews': 'prepared-work', 'phone': 'be-contacted', 'address': 'be-contacted', 'services': 'service-questionnaire', 'keywords': 'service-questionnaire', 'description': 'prepared-work'}
EVIDENCE = {'photos': ('photo-evidence.html', 'See the photo evidence'), 'posts': ('posts-evidence.html', 'See the post evidence'), 'services': ('services-evidence.html', 'See the service evidence'),
            'products': ('products-evidence.html', 'See the product evidence'), 'website': ('website-evidence.html', 'See what was checked')}


def score_cell(row):
    band = row['band']
    numeric = row['display'] is not None and row['status'] == 'scored'
    if row['value'] == 'Good so far':
        band = {**cfg['s']['incomplete_band'], 'label': ''}
    elif row['value'] == 'Needs confirmation' and row['key'] != 'integrity':
        band = {'color': '#2563EB', 'text': '#1E40AF', 'label': ''}
    elif not numeric:
        band = cfg['s']['unknown_band']
        if row['key'] == 'integrity' and row['value'] in ('Potential conflict', 'Action required'):
            band = {'color': '#F97316', 'text': '#9A3412', 'label': ''}
    label = f' <span class="ps-label" style="color:{band["text"]}">{band["label"]}</span>' if numeric else ''
    bar = f'<span class="ps-bar" aria-hidden="true"><i style="width:{row["display"]}%;background:{band["color"]}"></i></span>' if numeric else ''
    return f'<strong class="ps-value" style="color:{band["text"]}">{e(row["value"])}</strong>{label}{bar}<small style="display:block">{e(row["note"])}</small>'


def table_rows(t):
    body = []
    for row in R[t]['rows']:
        links = []
        if row['key'] in ANCHOR and row['status'] != 'not_applicable' and not (ANCHOR[row['key']] == 'service-questionnaire' and (t != 'handyman' and next(r for r in R[t]['rows'] if r['key'] == 'services')['status'] == 'not_applicable')):
            links.append(f'<a href="#{ANCHOR[row["key"]]}">See what is prepared</a>')
        if row['key'] in EVIDENCE:
            page, text = EVIDENCE[row['key']]
            links.append(f'<a href="{BASE}{page}#{t}">{text}</a>')
        body.append(f'''            <tr data-category="{row['key']}" data-status="{row['status']}">
              <th scope="row"><span class="ps-num">{row['number']}.</span> {e(row['label'])}</th>
              <td data-label="Optimization score">{score_cell(row)}</td>
              <td data-label="What we found">{e(row['found'])}</td>
              <td data-label="Why it matters to customers">{e(row['why'])}</td>
              <td data-label="Recommended improvement">{e(row['action'])} {' '.join(links)}</td>
            </tr>''')
    return '\n'.join(body)


def overall_card(t):
    o = R[t]['overall']
    band, shown, preliminary = o['band'], o['display'], o['status'] == 'preliminary'
    public = [r for r in R[t]['records'] if r['weight'] > 0]
    known = sum(1 for r in public if r['state'] in ('PASS', 'PARTIAL', 'FAIL'))
    note = f'Based on publicly visible information only. {"Preliminary: " if preliminary else ""}{up(o["coverage"])}% of the public assessment is verified, weighted by importance ({known} of {len(public)} public checks have a result). A connected assessment would check more.'
    return f'''<div class="card ps-overall" id="profile-score">
        <div class="ps-ring" role="img" aria-label="{shown} percent{", preliminary" if preliminary else ""}" style="background:radial-gradient(closest-side,#fff 78%,transparent 80% 100%),conic-gradient({band["color"]} {shown}%,#E5E7EB 0)"><span style="color:{band["text"]}">{shown}%</span></div>
        <div>
          <h2>Public profile optimization score</h2>
          <p class="ps-status" style="color:{band["text"]}">{shown}% — {band["label"]}{" (preliminary)" if preliminary else ""}</p>
          <p>{e(note)}</p>
        </div>
      </div>'''


STATE = {'PASS': 'Met', 'PARTIAL': 'Partly met', 'FAIL': 'Not met', 'UNKNOWN': 'Not verified', 'NOT_APPLICABLE': 'Does not apply'}


def method(t):
    parts = ''.join(f'<h4>{i}. {e(std["areas"][k]["title"])}</h4><ul>' + ''.join(f'<li><strong>{STATE[r["state"]]}</strong> · {e(r["label"])}</li>' for r in R[t]['records'] if r['area'] == k and r['weight'] > 0) + '</ul>'
                    for i, k in enumerate(std['order'], 1) if any(r['area'] == k and r['weight'] > 0 for r in R[t]['records']))
    return f'''<details id="score-method" class="ps-details">
          <summary>How your score is calculated</summary>
          <ul>
            <li>Greplio compares your public profile with its own documented checklist (version {std['version']}, awaiting approval). These are not Google ranking weights.</li>
            <li>Only information that can be seen publicly is scored. Items that need your connected profile or your confirmation are assessed after you connect.</li>
            <li>A public item that could not be verified is left out of the score and lowers the share of checks verified. It is not counted as missing.</li>
            <li>An area shows a percentage when at least {up(cfg['s']['category_coverage_minimum'])}% of its public checks are verified.</li>
            <li>This is not a Google score or a ranking prediction. It does not measure calls, visits or customers.</li>
          </ul>
          <details id="score-breakdown">
            <summary>See every public check</summary>
            {parts}
            <p><a href="{BASE}scoring-public.html">Full scoring specification</a></p>
          </details>
        </details>'''


LEGEND = '''<div class="legend" role="img" aria-label="Ranking legend: green positions 1 to 3, light green positions 4 to 10, orange positions 11 to 20, red not found in the first 20, gray unavailable">
<span><i class="seg-key seg-top3" aria-hidden="true"></i> Positions 1–3</span><span><i class="seg-key seg-top10" aria-hidden="true"></i> Positions 4–10</span><span><i class="seg-key seg-top20" aria-hidden="true"></i> Positions 11–20</span><span><i class="seg-key seg-none" aria-hidden="true"></i> Not found in first 20</span><span><i class="seg-key seg-unavailable" aria-hidden="true"></i> Unavailable</span></div>'''


def counts(scan):
    c = {'top3': 0, 'top10': 0, 'top20': 0, 'none': 0, 'unavailable': 0}
    for p in scan['points']:
        k = 'unavailable' if p['status'] == 'provider_failure' else 'none' if p['position'] is None else 'top3' if p['position'] <= 3 else 'top10' if p['position'] <= 10 else 'top20'
        c[k] += 1
    return c


def competitors(t):
    seen = {}
    for scan in GRID[t].values():
        for c in scan['competitors']:
            key = c.get('place_id') or c['name']
            row = seen.setdefault(key, {'name': c['name'], 'address': c.get('address'), 'rating': c.get('rating'), 'reviews': c.get('review_count'), 'top3': 0})
            row['top3'] += c.get('top_three_cells', 0)
    return sorted(seen.values(), key=lambda r: -r['top3'])[:5]


CHIP = {'Measured gap': 'status-fact', 'Needs confirmation': 'status-attention', 'Opportunity to explore': 'status-neutral', 'Maintenance': 'status-positive'}


def nav(t):
    items = ''.join(f'''<li><a href="#move-{p['key']}"><span class="priority-index" aria-hidden="true">{i}</span><span class="priority-copy"><strong>{e(p['title'])}</strong> <span>{e(p['found'])}</span> <em>{e(p['why'])}</em></span></a></li>''' for i, p in enumerate(R[t]['growth']['priorities'], 1))
    return f'<nav id="growth-priorities" class="priority-panel" aria-labelledby="priority-title"><h2 id="priority-title">What deserves your attention first</h2><ol class="priority-list">{items}</ol></nav>'


def action_cards(t):
    return ''.join(f'''<article class="card growth-action" id="move-{p['key']}"><div class="action-head"><div class="action-title"><span class="action-number" aria-hidden="true">{i}</span><h3>{e(p['title'])}</h3></div><span class="status-chip {CHIP[p['type']]}">{p['type']}</span></div>
<dl class="action-details"><div><dt>What we found</dt><dd>{e(p['found'])}</dd></div><div><dt>Why you should care</dt><dd>{e(p['why'])}</dd></div><div><dt>How it could help</dt><dd>{e(p['helps'])}</dd></div><div><dt>Greplio can</dt><dd>{e(p['greplio'])} Nothing is published without your approval.</dd></div><div><dt>You confirm</dt><dd>{e(p['confirm'])}</dd></div></dl></article>''' for i, p in enumerate(R[t]['growth']['priorities'], 1))


def listed_services(t):
    info = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
    return [s['title'] for s in info.get('services') or [] if s.get('title')]


def suggestions(t):
    if listed_services(t):
        return listed_services(t)
    names = []
    for item in AI[t].get('service_opportunities', {}).get('items') or []:
        n = clean(item['title'])
        if n and len(n) <= 48 and n not in names:
            names.append(n)
    return names[:9]


def phone_digits(value):
    return re.sub(r'\D', '', value or '')[-10:]


def fmt_phone(value):
    d = phone_digits(value)
    return f'{d[:3]}-{d[3:6]}-{d[6:]}' if len(d) == 10 else (value or 'Not shown')


def domain(url):
    return re.sub(r'^https?://(www\.)?', '', url or '').split('/')[0].split('?')[0] or 'Not listed'


def generic(t):
    info, rows = reports[t], {r['key']: r for r in R[t]['rows']}
    name, web, scans = info['name'], WEB.get(t, {}), GRID[t]
    records = {r['check']: r for r in R[t]['records']}
    observed = day(C[t]['info']['collected_at'])
    ranked = day(max(s['observed_at'] for s in scans.values()))
    center = R[t]['business'].get('address') or info['address']
    km = {s['radius_meters'] / 1000 for s in scans.values()}
    extent = f'About {sorted(km)[0] * 0.621371:.1f} miles from center to each edge'
    pr = R[t]['growth']['priorities']

    cards, plain, buttons, grids = '', '', '', []
    for i, (kw, scan) in enumerate(scans.items()):
        c, n = counts(scan), len(scan['points'])
        found = c['top3'] + c['top10'] + c['top20']
        meaning = ('This listing is in the first three in most sampled places.' if c['top3'] > n / 2 else
                   'In most sampled places, other listings appear in the first three, where customers see them first.' if found > n / 2 else
                   'In most sampled places, someone making this search would not find this listing in the first 20 results.')
        top = 'None in the top three.' if not c['top3'] else f'{c["top3"]} in the top three.'
        segs = ''.join(f'<span class="seg seg-{k}" style="width:{c[k] * 100 / n:g}%"></span>' for k in ['top3', 'top10', 'top20', 'none', 'unavailable'] if c[k])
        cards += f'''<article class="visibility-card"><div class="visibility-head"><h3>Someone searches “{e(kw)}”</h3><p><strong>Found in {found} of {n} locations.</strong> <span>{top}</span></p></div><div class="segmented-bar" role="img" aria-label="{e(kw)}: {c['top3']} positions 1 to 3, {c['top10']} positions 4 to 10, {c['top20']} positions 11 to 20, {c['none']} not found in the first 20, {c['unavailable']} unavailable">{segs}</div><p class="visibility-meaning">{meaning}</p></article>'''
        plain += f'<article class="ranking-plain-item"><h3>“{e(kw)}”</h3><p>Your listing appeared in the first 20 results in <strong>{found} of {n}</strong> sampled locations, and in the top three in <strong>{c["top3"]}</strong> of them.</p></article>'
        buttons += f'<button class="keyword-btn" type="button" data-keyword="{e(kw)}" aria-pressed="{str(i == 0).lower()}">{e(kw[:1].upper() + kw[1:])}</button>'
        grids.append({'keyword': kw, 'cells': [{'r': p['row'], 'c': p['column'], 'p': p['position'], **({'status': 'unavailable'} if p['status'] == 'provider_failure' else {})} for p in scan['points']]})
    first = counts(next(iter(scans.values())))
    stats = ''.join(f'<li><span class="shape shape-{k}" aria-hidden="true"></span><strong id="stat-{k}">{first[k]}</strong> {label}</li>' for k, label in
                    [('top3', 'positions 1–3'), ('top10', 'positions 4–10'), ('top20', 'positions 11–20'), ('none', 'not found in first 20'), ('unavailable', 'unavailable measurements')])

    offered = suggestions(t)
    options = ''.join(f'<label class="service-option"><input type="checkbox" value="{e(s)}"><span>{e(s)}</span></label>' for s in offered)
    services_block = ''
    if rows['services']['status'] != 'not_applicable':
        services_block = f'''<div class="subsection-head"><p class="kicker">Your services</p><h2>{f'Your listing shows {len(offered)} services. Are they current?' if listed_services(t) else f'We found {len(offered)} possible services to confirm.' if offered else 'Tell us which services you offer.'}</h2><p>Confirm which services you currently offer, so Greplio can prepare a more detailed Google profile for you.</p></div>
<div class="card service-builder" id="service-questionnaire"><div class="question-banner"><div><span class="card-kicker">One question for you</span><h3>Which services do you currently offer?</h3><p>Select only services you currently offer. Suggestions remain unconfirmed until you choose them.</p></div><span class="status-chip status-attention">None preselected</span></div>
<div class="service-columns"><fieldset><legend>Services you currently offer</legend><div class="service-group"><p class="service-group-label" id="suggestion-list-label">Suggestions from your public information <span>Unconfirmed until selected</span></p><div class="service-options" id="service-options" aria-labelledby="suggestion-list-label">{options}</div></div>
<div class="owner-provided-group"><p class="service-group-label">Owner-provided information</p><label class="service-option"><input id="other-service-toggle" type="checkbox" value="Other service"><span>I offer another service</span></label><div class="other-service-field"><label for="other-service-name">Name of the additional service</label><input id="other-service-name" type="text" maxlength="80" placeholder="Name of the service" disabled><p class="other-service-help">Included only when you enter a name. Prototype only; not saved or published.</p></div></div></fieldset>
<div class="preview-panel"><div class="preview-head"><div><span class="card-kicker">Greplio's proposed list</span><h3>Proposed services list</h3></div><span class="status-chip selection-status" id="selection-status">No services confirmed</span></div><p class="preview-intro" id="service-preview-intro"></p><div class="service-chips" id="service-preview-list" aria-live="polite"></div><p class="preview-summary" id="service-preview-summary" aria-live="polite"></p><p class="confirm-note"><span id="service-count">0 confirmed services</span> · Nothing is treated as a service you offer until you select it.</p></div></div></div>'''

    comp = competitors(t)
    total = len(scans) * 100
    mine = sum(counts(s)['top3'] for s in scans.values())
    line = lambda n, rating, reviews, top3, you=False: f'''<tr{' class="you-row"' if you else ''}><td data-label="Business"><span class="business-cell"><strong>{e(n)}</strong>{'<small>Your business</small>' if you else ''}</span></td><td data-label="Google rating">{e(rating if rating is not None else 'Not shown')}</td><td data-label="Reviews">{f'{reviews:,}' if reviews is not None else 'Not shown'}</td><td data-label="Top-three appearances"><span class="share-cell"><span class="share-value"><strong>{top3} of {total}</strong><span>{up(top3 * 100 / total)}%</span></span><span class="share-bar" role="img" aria-label="{e(n)}: {top3} of {total} top-three appearances"><span style="width:{min(100, top3 * 100 / total):.2f}%"></span></span></span></td></tr>'''
    listing = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
    rating = (listing.get('rating') or {}).get('value', info['rating'])
    review_count = (listing.get('rating') or {}).get('votes_count', info['reviews'])
    comparison = line(name, rating, review_count, mine, True) + ''.join(line(c['name'] + (f" · {c['address']}" if c['address'] and [x['name'] for x in comp].count(c['name']) > 1 else ''), c['rating'], c['reviews'], c['top3']) for c in comp)
    same = [c for c in comp if c['name'].lower() == name.lower()]
    same_note = f'<p class="table-note">A listing with the same name appears in the comparison ({e(same[0]["address"] or "address not shown")}). It may be another location; ownership is not assumed and results are not combined.</p>' if same else ''

    status = lambda key, good: (('status-positive', 'Working for you') if rows[key]['display'] is not None and rows[key]['display'] >= good else
                                ('status-attention', 'Worth improving') if rows[key]['display'] is not None else ('status-neutral', 'Needs confirmation'))
    factors = [('Clear, complete information (hours, address, phone)', '32%', ' '.join([rows['phone']['found'], rows['hours']['found']]), status('phone', 90)),
               ('The most or best reviews', '30%', rows['reviews']['found'], status('reviews', 80)),
               ('Clear pricing or a deal/offer', '29%', 'This report did not check your published prices or offers.', ('status-neutral', 'Not checked')),
               ('The closest, or able to come to the customer’s home', '27%', rows['service_areas']['found'] if rows['service_areas']['status'] != 'not_applicable' else f"Customers come to you at {info['address']}. Distance was not compared.", ('status-neutral', 'Not checked' if rows['service_areas']['status'] == 'not_applicable' else 'Needs confirmation')),
               ('The best star rating', '27%', f'{rating} stars from {review_count:,} public reviews.' if rating else 'No rating was returned.', ('status-positive', 'Working for you') if rating and rating >= 4.5 else ('status-attention', 'Worth improving')),
               ('The best photos', '18%', rows['photos']['found'], status('photos', 80))]
    factor_rows = ''.join(f'<tr><td data-label="What customers weigh"><span class="business-cell"><strong>{e(a)}</strong><span class="micro">{b} put it in their top three</span></span></td><td data-label="What we saw for you">{e(c)}</td><td data-label="Status"><span class="status-chip {s[0]}">{s[1]}</span></td></tr>' for a, b, c, s in factors)
    source_note = re.search(r'<p class="table-note">Six of the eleven factors.*?</p>', template, re.S).group(0)

    detail = lambda a, p, w: f'<div class="detail-row"><dt>Address</dt><dd>{e(a)}</dd></div><div class="detail-row"><dt>Phone</dt><dd>{e(p)}</dd></div><div class="detail-row"><dt>Website</dt><dd>{e(w)}</dd></div>'
    dialable = sorted({fmt_phone(urllib.parse.unquote(x)) for x in web.get('tel_links', [])})
    text = ' '.join(p['text'] for p in web.get('pages', []))
    street = re.sub(r'\W', '', info['address'].split(',')[0].lower())
    site_address = 'Same street address shown' if street and street in re.sub(r'\W', '', text.lower()) else 'Not found on the pages opened'
    site_card = f'''<article class="card contact-card"><span class="status-chip status-fact">Observed on your website</span><h3 style="margin-top:12px;">Your website</h3><dl class="detail-list">{detail(site_address, ', '.join(dialable) or 'No tap-to-call number found', domain(info['website']))}</dl></article>''' if web.get('pages') else '''<article class="card contact-card"><span class="status-chip status-neutral">Not observed</span><h3 style="margin-top:12px;">Your website</h3><p>No website is listed in the public data, so nothing could be compared.</p></article>'''
    match = 'CONFLICT' if records['phone.website_match']['evidence_status'] == 'conflict' else records['phone.website_match']['state']
    contact_title = 'Make sure customers call the right number.' if match == 'CONFLICT' else 'Make sure customers can reach you.'
    contact_lede = {'PASS': 'Your Google listing number also appears on your website.', 'PARTIAL': 'Your listing number appears on your website along with other numbers. Check that customers can tell which to call.',
                    'CONFLICT': 'Your Google listing and website show different numbers. That can be correct, for example for another location or call tracking, so please confirm.'}.get(match, 'Your listing contact details could not be compared with a website.')

    actions = action_cards(t)

    services_card = '''<article class="card prepared-card"><div class="prepared-head"><h3>Proposed services list</h3><span class="status-chip status-attention">Draft · updates with your selections</span></div><p id="prepared-services-count">0 confirmed services. Select from the questionnaire to prepare this draft.</p><div class="service-chips" id="prepared-services-preview" aria-label="Proposed services from your shared questionnaire selections"></div><p class="note-small">This draft uses the same selection state as the “One question for you” checklist. Prototype answers are not saved or published.</p><a class="text-link" href="#service-questionnaire">Review the same selections →</a></article>
<article class="card prepared-card"><div class="prepared-head"><h3>Draft business description</h3><span class="status-chip status-attention" id="prepared-description-status">Not generated · select services</span></div><p class="draft-text" id="prepared-description">Select at least one service you currently offer to generate this draft. No unconfirmed suggestion is included by default.</p><p class="note-small" id="prepared-description-note">The draft will use only services you select in this prototype.</p></article>''' if rows['services']['status'] != 'not_applicable' else ''
    prepared = f'''<div class="prepared-grid">{services_card}
<article class="card prepared-card"><div class="prepared-head"><h3>Review-request message</h3><span class="status-chip status-fact">Draft · ready to personalize</span></div><p class="draft-text">Hi [customer name], thank you for choosing {e(name)}. If you have a moment, would you leave an honest Google review of your experience? [your Google review link]</p><p>Send it the same neutral way to every genuine customer. No incentives, screening or pressure.</p></article>
<article class="card prepared-card"><div class="prepared-head"><h3>First-month improvement plan</h3><span class="status-chip status-fact">Plan · starts with your approval</span></div><ol><li><strong>Connect your Google profile.</strong> Greplio will read what your profile already holds.</li><li><strong>{e(pr[0]['title'])}.</strong> {e(pr[0]['confirm'])}</li><li><strong>{e(pr[1]['title'])}.</strong> {e(pr[1]['confirm'])}</li><li><strong>Review the first published changes.</strong> Repeated monthly scans are planned, not yet active.</li></ol></article></div>'''

    main = f'''<main id="main">
  <section class="hero" id="growth-summary" aria-labelledby="growth-title">
    <div class="container">
      <div class="hero-top">
        <div class="business-identity" aria-label="Reported business"><span class="biz-avatar" aria-hidden="true">{e(name[:1])}</span><span class="business-identity-text"><strong>{e(name)}</strong><span>{e(info['address'])}</span><span>Public profile observed {observed}</span></span></div>
        <p class="kicker">1 · Personalized growth summary</p>
        <h1 id="growth-title">{e(R[t]['growth']['headline'])}</h1>
      </div>
      {overall_card(t)}
      {nav(t)}
      <div class="card ps-table-card">
        <p class="kicker">2 · Profile optimization</p>
        <h2 id="ps-table-title">How well is your Google profile optimized?</h2>
        <table class="ps-table" aria-labelledby="ps-table-title">
          <thead><tr><th scope="col">Evaluated element</th><th scope="col">Optimization score</th><th scope="col">What we found</th><th scope="col">Why it matters to customers</th><th scope="col">Recommended improvement</th></tr></thead>
          <tbody>
{table_rows(t)}
          </tbody>
        </table>
        <!--legend-->
        {method(t)}
      </div>
      <div class="card opening-panel">
        <p class="kicker">3 · Google visibility</p>
        <h2 id="visibility-title">How easily can customers find you on Google?</h2>
        <p class="section1-plain">{e(R[t]['growth']['summary'])}</p>
        <p class="section1-plain">Each search was checked from 100 places around your listing. These are places searched, not customers. Your score above does not include these rankings.</p>
        <div class="visibility-stack">{cards}</div>
        {LEGEND}
        <p class="opening-method">Genuine 10×10 sample · 100 Google Maps locations per search · observed {ranked}. These are sampled rankings, not customer traffic. The coordinate map is in Section 4.</p>
      </div>
    </div>
  </section>
  <section id="be-discovered" aria-labelledby="discover-title"><div class="container">
    <div class="section-head"><p class="kicker">4 · Be discovered</p><h2 id="discover-title">Help more customers discover what you offer.</h2></div>
    <p class="section-lede">Greplio measured how often your listing appeared in {len(scans)} nearby Google Maps {'search' if len(scans) == 1 else 'searches'}. These describe only the audited listing.</p>
    <details class="card discover-card grid-details" id="coordinate-details" open><summary>See the detailed 10×10 coordinate grid</summary>
      <div class="card-head"><div><span class="card-kicker">Sampled coordinate evidence</span><h3>Your position in the sampled coordinate grid</h3></div><span class="badge badge-fact">Coordinate grid · not a street map</span></div>
      <div class="keyword-controls" role="group" aria-label="Choose a search keyword">{buttons}</div>
      <div class="map-frame"><span class="map-north" aria-hidden="true">N ↑</span><span class="map-extent" aria-hidden="true">{extent}</span><svg id="coordinate-map" viewBox="0 0 600 440" role="img" aria-labelledby="map-title map-desc"><title id="map-title">Sampled coordinate grid around {e(center)}</title><desc id="map-desc"></desc><rect class="map-background" x="0" y="0" width="600" height="440"></rect><g id="map-grid" aria-hidden="true"></g><g id="map-center" aria-hidden="true"></g><g id="map-points"></g></svg></div>
      <ul class="map-stats" aria-label="Ranking categories">{stats}</ul><p class="map-summary" id="map-summary" aria-live="polite"></p>
      <p class="method-note">Numbered markers show observed positions 1–20. A red outline means not found within the first 20; a gray dashed outline means an unavailable measurement. This is a coordinate grid, not a street map.</p>
    </details>
    <div class="ranking-plain" aria-label="Plain-language explanation of each measured search">{plain}</div>
    {LEGEND}
    <p class="method-note">These searches are a sample of map visibility, not proof of visibility for everything you offer. Ranking appearances are not search volume, customer traffic or lost sales.</p>
    {services_block}
  </div></section>
  <section id="be-chosen" aria-labelledby="chosen-title"><div class="container">
    <div class="section-head"><p class="kicker">5 · Be chosen</p><h2 id="chosen-title">Customers compare trust, reviews and visibility before they call.</h2></div>
    <p class="section-lede">Here is your listing beside the five listings that appeared most often in the top three of the same measured searches.</p>
    <div class="card table-shell"><table class="data-table comparison-table"><caption class="sr-only">{e(name)} compared with five listings by rating, reviews and sampled top-three appearances</caption><thead><tr><th scope="col">Business</th><th scope="col">Google rating</th><th scope="col">Reviews</th><th scope="col">Top-three appearances</th></tr></thead><tbody>{comparison}</tbody></table></div>
    <p class="table-note">Your rating and review count were observed {observed}; the other listings {ranked}. Top three means positions 1–3 in {len(scans)} {'search' if len(scans) == 1 else 'searches'} × 100 sampled locations. Some listings shown may not be direct competitors.</p>{same_note}
    <div class="factor-block"><h3>What customers weigh when choosing a local business</h3><div class="card table-shell"><table class="data-table factor-table"><caption class="sr-only">Six customer decision factors compared with the evidence in this report.</caption><thead><tr><th scope="col">What customers weigh</th><th scope="col">What we saw for you</th><th scope="col">Status</th></tr></thead><tbody>{factor_rows}</tbody></table></div>{source_note}</div>
  </div></section>
  <section id="be-contacted" aria-labelledby="contact-title"><div class="container">
    <div class="section-head"><p class="kicker">6 · Be contacted</p><h2 id="contact-title">{contact_title}</h2></div>
    <p class="section-lede">{contact_lede} Listing observed {observed}{f"; website observed {day(web['collected_at'])}" if web.get('pages') else ''}.</p>
    <div class="contact-grid"><article class="card contact-card"><span class="status-chip status-fact">Observed on your Google listing</span><h3 style="margin-top:12px;">Google listing</h3><dl class="detail-list">{detail(info['address'], fmt_phone(info['phone']), domain(info['website']))}</dl></article>{site_card}</div>
    <div class="confirm-card"><span class="status-chip status-attention">Needs your confirmation</span><h3 style="margin-top:12px;">What Greplio needs from you</h3><ul><li>Which phone number should customers use?</li><li>Is the address above current, and do customers visit it?</li><li>Are the listed opening hours, including holidays, correct?</li></ul><p>Once you confirm, Greplio can prepare corrected details for your approval. Nothing is published automatically.</p></div>
  </div></section>
  <section id="prepared-work" aria-labelledby="prepared-title"><div class="container">
    <div class="section-head"><p class="kicker">7 · Your action plan and prepared work</p><h2 id="prepared-title">Your next steps, with work prepared.</h2></div>
    <p class="section-lede">Each priority shows what was observed, why it could matter to customers, what Greplio can help with and what still needs you.</p>
    <div class="action-stack" id="growth-actions">{actions}</div>
    <div class="subsection-head"><p class="kicker">Prepared work</p><h2>Drafts ready for your review.</h2><p>These are drafts, not saved answers or published changes.</p></div>
    {prepared}
  </div></section>
'''
    legend = re.search(r'<ul class="ps-legend".*?</ul>', template, re.S).group(0)
    main = main.replace('<!--legend-->', legend)
    main = main.replace('<main id="main">', '<main id="main"><style>.service-options .service-option{max-width:100%}.service-options .service-option span{white-space:normal;overflow-wrap:anywhere;min-width:0}</style>')

    # Calculator and conversion section are the approved ones; only business statements change.
    closure = R[t]['context']['closure']
    banner = f'<div class="confirm-card" role="alert"><span class="status-chip status-attention">Please check this first</span><p>{e(closure)}</p></div>' if closure else ''
    main = main.replace('<div class="card ps-overall"', banner + '<div class="card ps-overall"', 1)
    tail = template[template.index('<section id="monthly-management"'):template.index('</main>')]
    found_first = next(iter(scans.items()))
    best = max(scans.items(), key=lambda kv: counts(kv[1])['top3'] + counts(kv[1])['top10'] + counts(kv[1])['top20'])
    c1 = counts(best[1])
    for old, new in {
        'Nearby customers can only choose you if you show up. Your listing was found in 95 of 100 sampled locations for “handyman plumber”, but in 12 for “handyman services”.': f'Nearby customers can only choose you if you show up. Your listing was found in {c1["top3"] + c1["top10"] + c1["top20"]} of 100 sampled locations for “{e(best[0])}”.',
        'People check reviews before they call, and your listing has 1.': f'People check reviews before they choose, and your listing has {review_count:,}.',
        'Your public profile did not show a services list.': 'A clear list of what you offer helps them decide.',
        'Your Google listing and website show different contact details.': 'Customers need one reliable way to reach you.',
    }.items():
        assert old in tail, old
        tail = tail.replace(old, new)
    tail = re.sub(r'href="mailto:[^"]*"', 'href="mailto:?subject=' + re.sub(r'[^A-Za-z0-9]+', '%20', f'Business Growth Report {name}') + '&amp;body=' + BASE.replace(':', '%3A') + FILES[t] + '"', tail)

    if not info['website']:
        for old, new in {'The first website comparison is in this report.': 'No website was listed, so no website comparison was made.',
                         'Checks your hours and contact details, compares Google with your website': 'Checks your hours and contact details'}.items():
            tail = tail.replace(old, new)
    page = template[:template.index('<main id="main">')] + main + tail + template[template.index('</main>'):]
    page = page.replace('Observed 23 December 2026', f'Observed {observed}')
    page = re.sub(r'<title>.*?</title>', f'<title>Business Growth Report — {e(name)}</title>', page, flags=re.S)
    page = re.sub(r'(<meta name="description" content=")[^"]*', lambda m: m.group(1) + e(f'Business Growth Report for {name}'), page)
    page = once(page, r'<footer>.*?</footer>', f'''<footer><div class="container"><p><strong>Greplio</strong> · Business Growth Report</p><p>Public listing observed {observed}; Google Maps rankings sampled {ranked} (10×10, depth 20). The analysis was prepared {day(R[t]['assessed_at'])}. Sampled rankings are not customer traffic.</p><p class="technical-audit-note">Interactive controls are illustrative and not connected to the product yet.</p></div></footer>''')

    # Script: same behavior, this business's measurements.
    lats = [next(p['lat'] for p in found_first[1]['points'] if p['row'] == i) for i in range(10)]
    lngs = [next(p['lng'] for p in found_first[1]['points'] if p['column'] == i) for i in range(10)]
    first_kw = json.dumps(found_first[0])
    page = once(page, r'const GRIDS = \[.*?\];\n', 'const GRIDS = ' + json.dumps(grids).replace('<', '\\u003c') + ';\n')
    page = once(page, r'const LATITUDES_BY_ROW = \[.*?\];', f'const LATITUDES_BY_ROW = {json.dumps(lats)};')
    page = once(page, r'const LONGITUDES_BY_COLUMN = \[.*?\];', f'const LONGITUDES_BY_COLUMN = {json.dumps(lngs)};')
    page = once(page, r'const CENTER = \[.*?\];', f'const CENTER = [{(lats[0] + lats[-1]) / 2}, {(lngs[0] + lngs[-1]) / 2}];')
    page = once(page, r'const notes = \{.*?\n      \};', 'const sentence = (keyword, n) => `${keyword}: the listing appeared in ${n.top3 + n.top10 + n.top20} of 100 sampled locations, with ${n.top3} in positions 1–3, ${n.top10} in positions 4–10, ${n.top20} in positions 11–20 and ${n.unavailable} unavailable measurements.`;')
    page = once(page, r"let currentKeyword = 'handyman plumber';", f'let currentKeyword = {first_kw};')
    page = once(page, r'mapSummary\.textContent = notes\[keyword\]\(counts\);', 'mapSummary.textContent = sentence(keyword, counts);')
    page = once(page, r"renderKeyword\('handyman plumber'\);", f'renderKeyword({first_kw});')
    page = once(page, r'preparedDescription\.textContent = `Vlad Can Fix Anything NYC offers these services: ', 'preparedDescription.textContent = `' + re.sub(r'[`\\$<]', '', name) + ' offers these services: ')
    page = once(page, r"const openingDots = \{.*?(?=    const serviceInputs)", '')
    page = page.replace('website-derived suggestion', 'suggestion').replace('Website-derived suggestion', 'Suggestion').replace('website suggestion', 'suggestion').replace('possible services on your website', 'possible services in your public information')
    for leftover in ['Vlad', 'handyman', '72nd', '98th']:
        body = re.sub(r'<style.*?</style>', '', page, flags=re.S)
        at = body.lower().find(leftover.lower())
        assert at < 0 or leftover.lower() in (name + ' ' + json.dumps(comp) + json.dumps(R[t]['rows']) + ' '.join(scans)).lower(), (t, leftover, body[max(0, at - 150):at + 100])
    return page


def vlad():
    t = 'handyman'
    page = template
    page = once(page, r'<div class="card ps-overall" id="profile-score">.*?</div>\s*</div>(?=\s*<nav)', overall_card(t))
    page = once(page, r'(?<=<tbody>\n)            <tr data-category.*?(?=\n          </tbody>\n        </table>\n        <ul class="ps-legend")', table_rows(t))
    page = once(page, r'<details id="score-method" class="ps-details">.*?</details>\s*</details>', method(t))
    rows = {r['key']: r for r in R[t]['rows']}
    page = once(page, r'<nav id="growth-priorities".*?</nav>', nav(t))
    page = once(page, r'(?<=<div class="action-stack" id="growth-actions">).*?(?=</div>\s*<div class="subsection-head">)', action_cards(t))
    keys = [p['key'] for p in R[t]['growth']['priorities']]
    for old_id, key in {'move-reviews': 'reputation', 'move-contact': 'contact', 'move-services': 'discovery'}.items():
        page = page.replace(f'href="#{old_id}"', f'href="#move-{key}"' if key in keys else 'href="#prepared-work"')
    page = once(page, r'(?<=<h1 id="growth-title">).*?(?=</h1>)', e(R[t]['growth']['headline']))
    for old, new in {
        'Your listing and website show different addresses and phone numbers. Hours were not compared.': 'Your listing and website show different addresses and phone numbers. Your listing shows 24 hours every day, while your website advertises emergency service; please confirm.',
        'Photos were not compared in this report.': rows['photos']['found'],
        'Not assessed</span>': 'Needs confirmation</span>',
    }.items():
        assert old in page, old
        page = page.replace(old, new)
    page = once(page, r'<p class="table-note">Classification note:.*?</p>', '')
    page = page.replace(f'{OLD}/photo-evidence.html', f'{NAME}/photo-evidence.html#handyman').replace(OLD, NAME)
    page = page.replace('Observed December 23, 2026</span>', f'Public profile observed {day(C[t]["info"]["collected_at"])}; rankings December 23, 2026</span>')
    page = page.replace('href="#move-contact">See the contact check', 'href="#be-contacted">See the contact check')
    page = page.replace('Observed 23 December 2026', f'Profile observed {day(C[t]["info"]["collected_at"])}').replace('about 5 km', 'about 3.1 miles').replace('About 5 km', 'About 3.1 miles')
    return page


OUT.mkdir(parents=True, exist_ok=True)
(OUT / 'index.html').write_text(vlad())
for t in TYPES:
    if t != 'handyman':
        (OUT / FILES[t]).write_text(generic(t))

# ---------- cross-section consistency ----------
claims = {}
for t in TYPES:
    body = re.sub(r'<(script|style|head)\b.*?</\1>', '', (OUT / FILES[t]).read_text(), flags=re.S)
    parts = re.split(r'<(?:section|nav|div class="card ps-table-card")\b[^>]*?(?:id="([\w-]+)")?[^>]*>', body)
    sections = {}
    for i in range(1, len(parts), 2):
        name = parts[i] or f'block{i}'
        sections[name] = sections.get(name, '') + ' ' + html.unescape(re.sub(r'<[^>]+>', ' ', parts[i + 1]))
    web, rows = WEB.get(t, {}), {r['key']: r for r in R[t]['rows']}
    records = {r['check']: r for r in R[t]['records']}
    claims[t] = {'facts': {'replies_seen': R[t]['context']['replies']['seen'] > 0, 'tel_link_seen': bool(web.get('tel_links')), 'https': bool(web.get('https')),
                           'booking_seen': records['booking.action_available']['state'] == 'PASS', 'products_unknown': rows['products']['status'] not in ('scored', 'not_applicable'),
                           'services_unknown': rows['services']['status'] not in ('scored', 'not_applicable'),
                           'weak_searches': sum(1 for s in R[t]['context']['visibility'] if s['top3'] * 2 < s['total'])}, 'sections': sections}
(STORE / 'claims0231.json').write_text(json.dumps(claims))
found = tinker('$o=[]; foreach(json_decode(file_get_contents(storage_path("app/private/profile-score/claims0231.json")), true) as $t=>$c){ $o[$t]=(new App\\Services\\ProfileOptimization\\Score\\Assessment\\ReportConsistency)->violations($c["facts"], $c["sections"]); } echo json_encode($o);')
assert not any(found.values()), found
(OUT / 'consistency.json').write_text(json.dumps({'rules': 'ReportConsistency', 'sections_checked': {t: len(c['sections']) for t, c in claims.items()}, 'violations': found}, indent=1))

# ---------- evidence and specification pages ----------


def doc(title, content):
    return f'''<!doctype html><html lang="en-US"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>{e(title)}</title>
<style>body{{font:15px/1.55 system-ui,sans-serif;color:#111827;max-width:1100px;margin:0 auto;padding:20px;overflow-wrap:anywhere}}table{{width:100%;border-collapse:collapse;margin:12px 0 24px;table-layout:fixed}}th,td{{border:1px solid #E5E7EB;padding:8px;text-align:left;vertical-align:top}}th{{background:#F9FAFB}}img{{max-width:100%;border:1px solid #E5E7EB}}a{{color:#6D28D9}}@media(max-width:600px){{table,tbody,tr,td{{display:block;width:auto}}thead{{display:none}}td::before{{content:attr(data-label);display:block;font-weight:600;font-size:12px}}tr{{border:1px solid #D1D5DB;margin-bottom:10px}}}}</style></head>
<body><p><a href="{BASE}review.html">Review index</a></p><h1>{e(title)}</h1>{content}</body></html>'''


def table(head, lines):
    return '<table><thead><tr>' + ''.join(f'<th>{e(h)}</th>' for h in head) + '</tr></thead><tbody>' + ''.join(
        '<tr>' + ''.join(f'<td data-label="{e(h)}">{v}</td>' for h, v in zip(head, line)) + '</tr>' for line in lines) + '</tbody></table>'


ACCESS = {'PUBLIC_OBSERVABLE': 'Public', 'PUBLIC_PARTIALLY_OBSERVABLE': 'Public, narrower question', 'CONNECTED_REQUIRED': 'Needs connection', 'OWNER_CONFIRMATION_REQUIRED': 'Needs owner'}


def check_rows(t, area):
    return table(['Check', 'Result', 'What was seen', 'Public report'], [[e(r['label']), STATE[r['state']] if r['weight'] > 0 or r['state'] == 'NOT_APPLICABLE' else 'Diagnostic or not in public scope', e(clean(r['explanation'])), ACCESS[r['access']]] for r in R[t]['records'] if r['area'] == area])


def drafts(t, task, note):
    items = AI[t].get(task, {}).get('items') or []
    return f'<h3>{e(note)}</h3><p>Drafts for the owner to check. Nothing is sent or published.</p>' + table(['Draft', 'Detail', 'Owner must confirm'], [[e(clean(i['title'])), e(clean(i['text'])), 'Yes' if i['owner_confirmation'] else 'No'] for i in items]) if items else ''


def per_business(area, task=None, note='', extra=lambda t: ''):
    return ''.join(f'<h2 id="{t}">{e(TYPES[t])}</h2>{extra(t)}{check_rows(t, area)}{drafts(t, task, note) if task else ""}' for t in TYPES)


def photo_note(t):
    total = next((r for r in R[t]['records'] if r['check'] == 'photos.total_count'), None)
    count = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0].get('total_photos')
    return table(['Observation', 'Value'], [['Public photos listed', f'{count:,}' if count else 'Not provided'], ['Photos inspected', '0: the map provider’s terms do not permit analysing its images, so none were used'],
                                           ['Latest photo date', 'Not provided'], ['Owner or customer uploads', 'Not identified'], ['Videos', 'Not provided. This does not mean there are none.'],
                                           ['Subjects to check', e(next(r['action'] for r in R[t]['rows'] if r['key'] == 'photos'))]])


def post_note(t):
    items = (C[t]['posts'].get('items') or [{}])[0].get('items') or []
    if not items:
        return '<p>No posts were returned from public data. That does not prove the business has never posted.</p>'
    note = next(r['explanation'] for r in R[t]['records'] if r['check'] == 'posts.latest')
    return f'<p>{e(note)} This is a sample of the newest posts, not necessarily the full history. Public data does not report post type or publication status.</p>' + table(
        ['Date', 'Has a link', 'Text'], [[e((p.get('post_date') or p.get('timestamp') or '')[:10]), 'Yes' if p.get('links') else 'No', e((p.get('post_text') or p.get('snippet') or '')[:220])] for p in items[:5]])


def web_note(t):
    w = WEB.get(t, {})
    if not w.get('pages'):
        return '<p>No website could be opened for this business.</p>'
    return table(['Observation', 'Value'], [['Visited', e(day(w['collected_at']))], ['Response', w['status']], ['Secure connection', 'Yes' if w['https'] else 'No'], ['Fits a phone screen', 'Yes' if w['overflow'] <= 1 else 'No'],
                                            ['Load time, one test', f'{w["load_ms"] / 1000:.1f} s'], ['Pages opened', len(w['pages'])], ['Tap-to-call numbers', e(', '.join(sorted({fmt_phone(urllib.parse.unquote(x)) for x in w['tel_links']})) or 'None')],
                                            ['Booking or ordering links', len(w['booking_links'])], ['Social links', e(', '.join(domain(s['url']) for s in w['social']) or 'None')]])


pages = {
    'photo-evidence.html': ('Photo assessment evidence', per_business('photos', 'photos', 'Suggested photos', photo_note)),
    'posts-evidence.html': ('Post assessment evidence', per_business('posts', 'posts', 'Post ideas', post_note)),
    'services-evidence.html': ('Service assessment evidence', per_business('services', 'service_opportunities', 'Possible services to confirm')),
    'products-evidence.html': ('Product assessment evidence', per_business('products')),
    'website-evidence.html': ('Website collection evidence', '<p>Read-only visits: pages were opened and read; no form was submitted, nothing was booked or sent.</p>' + per_business('website', extra=web_note)),
}

by_access = {a: [c for c in checks.values() if c['access'] == a and c['scored']] for a in ACCESS}
spec_common = f'''<p>Version {std['version']}, proposed and not approved. These are Greplio measurement weights, not Google ranking weights.</p>
<ul><li>Met = 1, partly met = 0.5, not met = 0. Quantities use a documented continuous share. Unknown is left out of the score and kept in coverage. Does not apply leaves both.</li>
<li>Score = 100 × weighted points earned ÷ weighted points assessed. Coverage = 100 × assessed weight ÷ applicable weight. Only displayed numbers are rounded.</li>
<li>An area needs {up(cfg['s']['category_coverage_minimum'])}% coverage for a percentage; below {up(cfg['s']['overall_coverage_minimum'])}% overall the result is preliminary.</li>
<li>Checks that read the same observation as another are diagnostic. These failures count once: {e('; '.join(f'{a} within {b}' for a, b in std['implied'].items()))}.</li></ul>'''
weights = table(['Parent area', 'Weight', 'Areas and points'], [[e(c['label']), c['weight'], e(', '.join(f"{a['title']} {a['points']}" for a in std['areas'].values() if a['parent'] == k))] for k, c in cfg['s']['categories'].items()])
pages['scoring-public.html'] = ('Public assessment scoring', spec_common + f'''<h2>Public scope</h2><p>Only public and narrower-public checks are scored. A parent area counts for the share of its weight that is publicly observable, so connected-only checks are removed without scaling anything up. Scored checks: {len(by_access['PUBLIC_OBSERVABLE'])} public, {len(by_access['PUBLIC_PARTIALLY_OBSERVABLE'])} narrower public, {len(by_access['CONNECTED_REQUIRED'])} need a connection, {len(by_access['OWNER_CONFIRMATION_REQUIRED'])} need the owner.</p>''' + weights
                               + '<h2>What each narrower public check measures</h2>' + table(['Check', 'Public measure'], [[e(k), e(v)] for k, v in std['access']['partial'].items()]))
pages['scoring-connected.html'] = ('Connected assessment scoring', spec_common + '<h2>Connected scope</h2><p>Every applicable check is in scope with the full parent weights. Owner-required checks accept only owner-confirmed or connected evidence. <strong>No connected profile was available, so this scope has not been run against live data and no connected score is reported.</strong></p>' + weights)
pages['check-registry.html'] = ('Atomic check registry', f'<p>{len(checks)} checks; {sum(c["scored"] for c in checks.values())} scored.</p>' + table(['Check', 'Area', 'Meaning', 'Sources', 'Rule', 'Public report', 'Scored'], [[e(k), e(std['areas'][c['area']]['title']), e(c['label']), e(', '.join(c['sources'])), e(c['rule']), ACCESS[c['access']], 'Yes' if c['scored'] else 'Diagnostic'] for k, c in checks.items()]))

got = lambda fn: sum(1 for t in TYPES if fn(t))
listing = {t: (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0] for t in TYPES}
items = lambda kind, t: (C[t][kind].get('items') or [{}])[0].get('items') or []
F = 'place_id or cid, location, language'
matrix = [
    ['Category, address, phone, website', 'DataForSEO business info', F, 'category, address, phone, url', got(lambda t: listing[t].get('category')), 'RUNTIME_VERIFIED', 'null means not returned'],
    ['Additional categories', 'DataForSEO business info', F, 'additional_categories', got(lambda t: listing[t].get('additional_categories')), 'PARTIALLY_AVAILABLE', 'null does not mean none'],
    ['Services', 'DataForSEO business info', F, 'services', got(lambda t: listing[t].get('services')), 'PARTIALLY_AVAILABLE', 'null does not mean none'],
    ['Description', 'DataForSEO business info', F, 'description', got(lambda t: listing[t].get('description')), 'PARTIALLY_AVAILABLE', 'null does not mean none'],
    ['Attributes', 'DataForSEO business info', F, 'attributes', got(lambda t: listing[t].get('attributes')), 'PARTIALLY_AVAILABLE', 'absent attribute is unknown'],
    ['Hours', 'DataForSEO business info', F, 'work_time', got(lambda t: listing[t].get('work_time')), 'PARTIALLY_AVAILABLE', 'no holiday hours'],
    ['Total photo count', 'DataForSEO business info', F, 'total_photos', got(lambda t: listing[t].get('total_photos')), 'RUNTIME_VERIFIED', 'count of all uploaders'],
    ['Photo images', 'Google Places media', 'not requested', 'none', 0, 'UNSUPPORTED', 'Maps Platform terms 3.2.3: no extraction or content creation from Maps content'],
    ['Posts', 'DataForSEO business updates', F + ', depth 20', 'post_text, timestamp, links', got(lambda t: items('posts', t)), 'PARTIALLY_AVAILABLE', 'empty list does not mean none; no status field'],
    ['Reviews and replies', 'DataForSEO Google reviews', F + ', newest 50', 'timestamp, owner_answer, owner_timestamp', got(lambda t: items('reviews', t)), 'RUNTIME_VERIFIED', 'sample; edited reply dates can precede the review'],
    ['Map rankings', 'DataForSEO Maps live', 'keyword, coordinate, depth 20', 'rank_group', 6, 'RUNTIME_VERIFIED', 'sampled positions, not traffic'],
    ['Website and social links', 'Greplio read-only visit', 'listed website, phone viewport', 'pages, tel links, social links', got(lambda t: WEB.get(t, {}).get('pages')), 'RUNTIME_VERIFIED', 'single visit; blocked social pages stay unknown'],
    ['Upload dates, media categories', 'Google Media API', 'connected location', 'createTime', 0, 'DOCUMENTED_ONLY', '1970-01-01 is a placeholder and is rejected'],
    ['Services, attributes, special hours, service areas', 'Google Business Information API', 'connected location', 'locations', 0, 'DOCUMENTED_ONLY', 'configured values may differ from published'],
    ['Post status', 'Google Local Posts API', 'connected location', 'state', 0, 'DOCUMENTED_ONLY', 'only LIVE counts'],
    ['Action links', 'Google Place Actions API', 'connected location', 'placeActionLinks', 0, 'DOCUMENTED_ONLY', ''],
    ['Verification and control', 'Google Verifications API', 'connected location', 'hasVoiceOfMerchant', 0, 'DOCUMENTED_ONLY', 'public claimed flag is not verification'],
    ['Interactions', 'Google Performance API', 'connected location', 'daily metrics', 0, 'DOCUMENTED_ONLY', 'clicks are not sales'],
    ['Products', 'Owner or Merchant Center', 'authorized inventory', 'products', 0, 'UNSUPPORTED', 'no public source used'],
]
pages['source-matrix.html'] = ('Source capability matrix', '<p>Runtime status reflects six real businesses on December 24, 2026. Not used because discontinued: Q&amp;A API, Business Messages, Business Calls API, healthcare-specific endpoints, local post insights. Provider data is kept privately and only customer-safe findings are published.</p>'
                               + table(['Field', 'Source', 'Of 6 with data', 'Status', 'Meaning of blanks and limits'], [[e(r[0]), e(r[1].replace('DataForSEO', 'Public listing provider:')), e(r[4]), e(r[5]), e(r[6])] for r in matrix]))

v22 = {t: load(f'r023-{t}.json') for t in TYPES}
cross, ai_lines = [], []
for t in TYPES:
    old, new = v22[t], R[t]
    scored = [r for r in new['records'] if r['weight'] > 0]
    assessed = [r for r in scored if r['state'] in ('PASS', 'PARTIAL', 'FAIL')]
    cross.append([e(TYPES[t]), f"{old['overall']['display']}% ({up(old['overall']['coverage'])}% verified)", f"{new['overall']['display']}%{' preliminary' if new['overall']['status'] == 'preliminary' else ''}",
                  f"{up(new['overall']['coverage'])}%", len(scored), len(assessed), len(scored) - len(assessed), f"{up(new['full_availability'])}%",
                  sum(1 for r in new['records'] if r['full_weight'] > 0 and r['access'] == 'CONNECTED_REQUIRED'), sum(1 for r in new['records'] if r['full_weight'] > 0 and r['access'] == 'OWNER_CONFIRMATION_REQUIRED')])
    done = [k for k, v in AI[t].items() if v['status'] == 'success']
    skipped = [f"{k}: {v.get('reason', v['status'])}" for k, v in AI[t].items() if v['status'] != 'success']
    ai_lines.append([e(TYPES[t]), len(done), e('; '.join(skipped) or 'None'), sum(len(AI[t][k].get('findings') or []) for k in done), sum(len(AI[t][k].get('items') or []) for k in done), sum(len(AI[t][k].get('rejected') or []) for k in done)])
CROSS_HEAD = ['Business', 'Previous (02.3)', 'New public score', 'Public coverage', 'Public checks', 'Assessed', 'Unknown', 'Full availability', 'Connected-only', 'Owner-required']
pages['cross-business.html'] = ('Cross-business comparison', table(CROSS_HEAD, cross) + '''<h2>Why scores changed</h2><ul>
<li><strong>Rules:</strong> a different website number is now a question for the owner, not a failure; reply quality needs an observed reply; a service-area business is not asked to publish a street address.</li>
<li><strong>Evidence:</strong> listing photos are no longer analysed; review counts use one current snapshot; AI tasks were run again with stricter rules.</li>
<li><strong>No business improved.</strong> Nothing was changed on any profile.</li></ul>
<p>Coverage differs between businesses, so these scores are not a ranking of the businesses.</p>''')
pages['ai-results.html'] = ('AI assessment results', '<p>Each task has its own versioned draft instruction and grounding check. AI never sets weights or computes a score.</p>' + table(['Business', 'Tasks completed', 'Not run', 'Findings', 'Drafts', 'Rejected by grounding'], ai_lines)
                            + table(['Task', 'Checks it may assess'], [[e(x['title']), e(', '.join(x['checks']) or 'Drafts and explanations only')] for x in cfg['ai']['tasks'].values()]))
pages['factual-verification.html'] = ('Factual verification', table(['Business', 'Listing observed', 'Website visited', 'Rankings sampled', 'Phone on website', 'Posts returned', 'Photos looked at'], [
    [e(TYPES[t]), day(C[t]['info']['collected_at']), day(WEB[t]['collected_at']) if WEB.get(t, {}).get('pages') else 'No website', day(max(s['observed_at'] for s in GRID[t].values())) if t in GRID else 'December 23, 2026',
     STATE[next(r['state'] for r in R[t]['records'] if r['check'] == 'phone.website_match')], len(items('posts', t)), f"{0} of {(listing[t].get('total_photos') or 0):,}"] for t in TYPES])
    + '<p>Vlad: the audited listing is 158 W 72nd St. The 254 W 98th St listing stays separate and ownership is not assumed. Listing number ends 2054; the website shows 646-504-3330; neither is called wrong. Listing hours show 24 hours every day while the website advertises emergency service; the owner must confirm.</p>')

links = [(f'{TYPES[t]} report (also the standalone HTML)', BASE + FILES[t]) for t in TYPES] + [('Previous version (02.3)', 'https://dev.greplio.com/design-final-candidate-02-3/review.html')] + [(pages[f][0], BASE + f) for f in pages] + [('Browser QA results', BASE + 'qa.json'), ('Cross-section consistency results', BASE + 'consistency.json'), ('Independent review results', BASE + 'independent-review.html'), ('Standalone HTML files (ZIP)', BASE + 'standalone-html.zip'), ('Automated test results', BASE + 'test-results.txt')]
shots = [f'{t}-{n}' for t in TYPES for n in ['1440', '1440-full', '390', '390-full']] + ['handyman-table-1440', 'handyman-hero-1440']
before = table(['Area', 'Vlad 02.3', 'Vlad 02.3.1'], [[e(r['label']), e(next((('Needs verification' if x['display'] is None else str(x['display']) + '%') for x in v22['handyman']['rows'] if x['key'] == r['key']), 'Grouped, not shown alone')), e(r['value'])] for r in R['handyman']['rows']])
pages['before-after.html'] = ('Before and after (02.3 to 02.3.1)', before + table(CROSS_HEAD, cross))
links.append(('Before-and-after comparison', BASE + 'before-after.html'))
pages['review.html'] = ('FINAL-CANDIDATE-02.3.1 review index', '<p>Awaiting independent review and owner approval. Not accepted; not deployed to production.</p><ul>' + ''.join(f'<li>{e(a)}: <a href="{u}">{u}</a></li>' for a, u in links)
                        + ''.join(f'<li>Screenshot {s}: <a href="{BASE}screenshots/{s}.png">{BASE}screenshots/{s}.png</a></li>' for s in shots) + '</ul>')
for name, (title, content) in pages.items():
    (OUT / name).write_text(doc(title, content))
for line in cross:
    print(line[:4], line[7])

# ---------- repository documentation (internal: provider names and instructions stay here) ----------
DOCS = pathlib.Path('docs/ai-gbp-manager')
EVID = DOCS / 'evidence/assessment-1.6'
EVID.mkdir(parents=True, exist_ok=True)


def md(head, lines):
    cell = lambda v: str(v).replace('|', '/').replace('\n', ' ')
    return '\n'.join(['| ' + ' | '.join(head) + ' |', '|' + '---|' * len(head)] + ['| ' + ' | '.join(cell(v) for v in line) + ' |' for line in lines]) + '\n'


previous = subprocess.check_output(['git', 'show', '6bfc1350:docs/ai-gbp-manager/BUSINESS-PROFILE-ASSESSMENT-STANDARD.md'], text=True)
kept = ''.join(part for part in re.split(r'(?m)^(?=## )', previous) if part.split('\n')[0] in ('## Category-capability registry', '## Customer terminology', '## Recurring management (planned, not active)', '## Monthly measurement', '## Official sources (read 2026-12-24)'))
areas = ''
for i, key in enumerate(std['order'], 1):
    a = std['areas'][key]
    areas += f"\n### {i}. {a['title']} (`{key}`)\n\n{a['outcome']}\n\n" + md(['Check', 'Meaning', 'Public access', 'Scored'], [[k, c['label'], c['access'], 'yes' if c['scored'] else 'diagnostic'] for k, c in checks.items() if c['area'] == key])
rules = """## Permanent rules (FINAL-CANDIDATE-02.3.1)

1. Customer acquisition comes first. The public report gives value before any connection.
2. Public and connected assessment are separate scopes of one engine. No connected score is shown without a genuine connected profile.
3. All nineteen areas are shown individually, in the permanent order, in the five-column table (cards on phones). Internal scoring groups never drive the layout.
4. Every row explains why it matters to customers.
5. Unknown is not failure. Not applicable is not unknown. No invented evidence, inflated score or duplicate deduction.
6. An area judged only on a narrower public question is never labelled Excellent.
7. Full-width headline, single column, numbered sections and rows, semantic colors.
8. Every business gets the same AI tasks. AI never sets weights or scores; unsupported output is rejected; external content is untrusted.
9. Ranking evidence is a genuine 10x10 sample. Provider cost is not capped arbitrarily.
10. Earlier report versions are preserved. Acceptance comes only from independent review.
11. Reply quality needs observed replies. A different phone number is a question, not a proven error. A service-area business is not asked to publish an address.
12. Listing images from Google Maps Platform are not downloaded or analysed.
13. The headline and priorities come from observed evidence, never from the score alone. No deficiency is invented.
14. A partly verified area is never shown as completely optimized. Coverage is weighted and labelled so.
"""
(DOCS / 'BUSINESS-PROFILE-ASSESSMENT-STANDARD.md').write_text(f"""# Business Profile Assessment Standard {std['version']} (PROPOSED, not accepted)

Generated by `scripts/build-design-final-candidate-02-3-1.py` from `config/profile_assessment.php`. Edit the config, not this file.
These are Greplio measurement weights, not Google ranking weights.

{rules}
## Eligibility and scope

Each check is classified before any business is assessed: PUBLIC_OBSERVABLE, PUBLIC_PARTIALLY_OBSERVABLE (a narrower documented question), CONNECTED_REQUIRED or OWNER_CONFIRMATION_REQUIRED.
Public scope scores only the first two. Connected scope scores every applicable check. Unreturned eligible public data stays UNKNOWN and stays in public coverage.

## Scoring

PASS 1, PARTIAL 0.5, FAIL 0. score = 100 x earned / assessed weight; coverage = 100 x assessed / applicable weight. A parent area in public scope counts only for its public share.

## Deduplication

One observation is deducted once. These checks are folded into another: {'; '.join(f'{a} into {b}' for a, b in std['implied'].items())}.
Checks reading the same observation as another are diagnostic.

{kept}
## Areas and check registry
{areas}
## Source capability matrix

See `evidence/assessment-1.6/source-matrix.md`.

## AI task definitions

See `evidence/assessment-1.6/ai-tasks.md`.

## Version history and monthly comparison

- 1.3: first 19-area draft. 1.4: atomic checks and AI tasks (02.2). 1.5: public and connected scopes, deduplication, integrity alerts, published-post states, website visits. 1.6 (02.3.1): contact, reply-quality, address and photo rules; evidence-based priorities and cross-section checks.
- Scores are comparable month to month only within the same standard version and scope, with coverage shown beside each. A change of version is a method change, not a business change.
""")
(EVID / 'source-matrix.md').write_text('# Source capability matrix (runtime status: six businesses, 2026-12-24)\n\n' + md(['Field', 'Source', 'Request parameters', 'Returned fields', 'Of 6 with data', 'Status', 'Blank, empty and timestamp meaning'], matrix))
(EVID / 'ai-tasks.md').write_text('# AI assessment tasks (version 1)\n\n' + md(['Task', 'Instruction', 'Checks'], [[x['title'], x['instruction'], ', '.join(x['checks']) or 'drafts only'] for x in cfg['ai']['tasks'].values()]))
(EVID / 'cross-business.md').write_text('# Cross-business comparison\n\n' + md(CROSS_HEAD, [[html.unescape(str(v)) for v in line] for line in cross]))

