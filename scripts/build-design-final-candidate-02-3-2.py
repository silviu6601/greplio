#!/usr/bin/env python3
"""FINAL-CANDIDATE-02.3.2: commercial intelligence and report quality, six businesses.

Vlad keeps the approved 02.2 page: the score, table, priorities, contact facts and drafts are refreshed.
The other five reports are composed from the same style sheet, script and components.
Reports are written to private storage and opened through expiring capability links.
Run: python3 -I scripts/build-design-final-candidate-02-3-2.py (after scripts/assess-design-candidate.php)
"""
import datetime, html, json, pathlib, re, subprocess, urllib.parse

OLD, NAME = 'design-final-candidate-02-2-vlad-growth-report', 'design-final-candidate-02-3-2-r2'
REVIEW = pathlib.Path('storage/app/private/review')
OUT = REVIEW / NAME
STORE = pathlib.Path('storage/app/private/profile-score')
TYPES = {'handyman': 'Handyman (Vlad)', 'plumber': 'Plumber', 'dental': 'Dental practice', 'restaurant': 'Restaurant', 'retail': 'Retail store', 'hotel': 'Hotel'}
FILES = {t: 'index.html' if t == 'handyman' else f'{t}.html' for t in TYPES}

e = lambda v: html.escape(str(v), quote=True)
up = lambda v: int((v or 0) + 0.5 + 1e-9)
load = lambda f: json.loads((STORE / f).read_text())
tinker = lambda code: json.loads(subprocess.check_output(['php', 'artisan', 'tinker', '--execute', code], text=True))


EXPIRES_FILE = STORE / 'expires0232.txt'
if not EXPIRES_FILE.exists():
    EXPIRES_FILE.write_text(str(int(datetime.datetime.now().timestamp()) + 30 * 86400))
EXPIRES = int(EXPIRES_FILE.read_text())
access = lambda set_name: subprocess.check_output(['php', 'artisan', 'tinker', '--execute', f'echo App\\Support\\ReviewAccess::url("{set_name}", "", {EXPIRES});'], text=True).strip().rstrip('/') + '/'
BASE = access(NAME)


def day(value):
    d = datetime.datetime.fromisoformat(value.replace('Z', '+00:00')) if value else None
    return f'{d:%B} {d.day}, {d.year}' if d else 'date not recorded'


cfg = tinker('echo json_encode(["a" => config("profile_assessment"), "s" => config("profile_score"), "ai" => config("profile_assessment_ai"), "checks" => (new App\\Services\\ProfileOptimization\\Score\\Assessment\\ProfileAssessment)->catalogue()]);')
reports = tinker('''$o=[]; foreach(["handyman"=>668,"plumber"=>659,"dental"=>629,"restaurant"=>660,"retail"=>614,"hotel"=>615] as $t=>$id){$r=App\\Models\\ProspectReport::find($id); $f=app(App\\Services\\ProfileOptimization\\Score\\ProfileScoreEvidence::class)->factsFromReport($r); $o[$t]=["name"=>$r->business_name,"address"=>$f["address"],"phone"=>$f["phone"]??null,"website"=>$f["website"]??null,"place_id"=>$r->place_id,"rating"=>data_get($r->business_snapshot,"rating"),"reviews"=>data_get($r->business_snapshot,"review_count"),"website_observed"=>data_get($r->website_evidence,"pages.0.observed_at"),"ranked"=>data_get($r->search_visibility,"queries.0.observed_at")];} echo json_encode($o);''')
std, checks = cfg['a'], cfg['checks']
R = {t: load(f'r0232-{t}.json') for t in TYPES}
AI = {t: load(f'ai0232-{t}.json')['tasks'] for t in TYPES}
C = {t: load(f'c022-{t}.json') for t in TYPES}
WEB = load('web023.json')
GRID = {t: load(f'grid023-{t}.json') for t in TYPES if t != 'handyman'}
EXTRA = {t: load(f'grid0232-{t}.json') if (STORE / f'grid0232-{t}.json').exists() else {} for t in TYPES}
for t in GRID:
    GRID[t].update(EXTRA[t])
RELEVANCE = {t: {x['keyword']: x['relevance'] for x in R[t]['growth']['searches']} for t in TYPES}
relevant = lambda t: [k for k in GRID[t] if RELEVANCE[t][k]['commercial']]
TERMS = {t: tinker(f'echo json_encode((new App\\Services\\ProfileOptimization\\Score\\Assessment\\GrowthPriorities)->terms({json.dumps(R[t]["business"]["vertical"])}));') for t in TYPES}
for t in TYPES:
    assert [r['key'] for r in R[t]['rows']] == std['order'], t

SERVICE_TERMS = std['service_terms']
drafted = {t: next((i['text'] for i in AI[t].get('description', {}).get('items') or [] if len(i['text']) > 80), '') for t in TYPES}
(STORE / 'drafted0232.json').write_text(json.dumps(drafted))
PUBLISHABLE = tinker('echo json_encode(array_map((new App\\Services\\ProfileOptimization\\Score\\Assessment\\ProfileAssessmentAi(app(App\\Services\\AiBrain\\PromptRegistryService::class), app(App\\Services\\AiBrain\\AiProviderRouter::class), app(App\\Services\\AiBrain\\BudgetGuard::class)))->publishable(...), json_decode(file_get_contents(storage_path("app/private/profile-score/drafted0232.json")), true)));')
template = (REVIEW / OLD / 'index.html').read_text()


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
        if row['key'] in ANCHOR and row['status'] != 'not_applicable' and (R[t]['operating']['eligible'] or row['key'] in ('reviews', 'phone', 'address')) and not (ANCHOR[row['key']] == 'service-questionnaire' and (t != 'handyman' and next(r for r in R[t]['rows'] if r['key'] == 'services')['status'] == 'not_applicable')):
            links.append(f'<a href="#{ANCHOR[row["key"]] if R[t]["operating"]["eligible"] or row["key"] != "reviews" else "prepared-work"}">See what is prepared</a>')
        if row['key'] in EVIDENCE:
            page, text = EVIDENCE[row['key']]
            links.append(f'<a href="{BASE}details-{t}.html#{row["key"]}">{text}</a>')
        body.append(f'''            <tr data-category="{row['key']}" data-status="{row['status']}">
              <th scope="row"><span class="ps-num">{row['number']}.</span> {e(row['label'])}</th>
              <td data-label="Optimization score">{score_cell(row)}</td>
              <td data-label="What we found">{e(row['found'])}</td>
              <td data-label="Why it matters to customers">{e(row['why'])}</td>
              <td data-label="Recommended improvement">{e(row['action'])} {' '.join(links)}</td>
            </tr>''')
    return '\n'.join(body)


def public_counts(t):
    public = [r for r in R[t]['records'] if r['weight'] > 0]
    return sum(1 for r in public if r['state'] in ('PASS', 'PARTIAL', 'FAIL')), len(public)


def overall_card(t):
    o = R[t]['overall']
    band, shown, preliminary = o['band'], o['display'], o['status'] == 'preliminary'
    held = not R[t]['operating']['eligible']
    color, text = ('#F97316', '#9A3412') if held else (band['color'], band['text'])
    status = f'{shown}% — On hold: confirm you are trading' if held else f'{shown}% — {band["label"]}{" (preliminary)" if preliminary else ""}'
    note = ('This measures listing details only. It cannot show whether you are open.' if held else
            'How complete your public profile details are. It does not measure where you rank.')
    return f'''<div class="card ps-overall" id="profile-score">
        <div class="ps-ring" role="img" aria-label="{shown} percent{", preliminary" if preliminary else ""}" style="background:radial-gradient(closest-side,#fff 78%,transparent 80% 100%),conic-gradient({color} {shown}%,#E5E7EB 0)"><span style="color:{text}">{shown}%</span></div>
        <div>
          <h2>Public profile optimization score</h2>
          <p class="ps-status" style="color:{text}">{status}</p>
          <p>{e(note)} <a href="#score-method">How it is calculated</a></p>
        </div>
      </div>'''


STATE = {'PASS': 'Met', 'PARTIAL': 'Partly met', 'FAIL': 'Not met', 'UNKNOWN': 'Not verified', 'NOT_APPLICABLE': 'Does not apply'}


def method(t):
    parts = ''.join(f'<h4>{i}. {e(std["areas"][k]["title"])}</h4><ul>' + ''.join(f'<li><strong>{STATE[r["state"]]}</strong> · {e(r["label"])}</li>' for r in R[t]['records'] if r['area'] == k and r['weight'] > 0) + '</ul>'
                    for i, k in enumerate(std['order'], 1) if any(r['area'] == k and r['weight'] > 0 for r in R[t]['records']))
    return f'''<details id="score-method" class="ps-details">
          <summary>How your score is calculated</summary>
          <p>{e(f'{up(R[t]["overall"]["coverage"])}% of the public assessment is verified, weighted by importance: {public_counts(t)[0]} of {public_counts(t)[1]} public checks have a result. A connected assessment would check more.')}</p>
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
    for keyword in relevant(t) or list(GRID[t]):
        scan = GRID[t][keyword]
        for c in scan['competitors']:
            key = c.get('place_id') or c['name']
            row = seen.setdefault(key, {'name': c['name'], 'address': c.get('address'), 'rating': c.get('rating'), 'reviews': c.get('review_count'), 'top3': 0})
            row['top3'] += c.get('top_three_cells', 0)
    # A venue at the business's own address is part of it, not a competitor.
    street = lambda a: re.sub(r'\W', '', (a or '').split(',')[0].lower())
    mine = street(reports[t]['address'])
    return sorted((r for r in seen.values() if not mine or street(r['address']) != mine), key=lambda r: -r['top3'])[:5]


CHIP = {'Measured gap': 'status-fact', 'Needs confirmation': 'status-attention', 'Opportunity to explore': 'status-neutral', 'Maintenance': 'status-positive'}


def nav(t):
    items = ''.join(f'''<li><a href="#move-{p['key']}"><span class="priority-index" aria-hidden="true">{i}</span><span class="priority-copy"><strong>{e(p['title'])}</strong> <em>{e(p['why'])}</em></span></a></li>''' for i, p in enumerate(R[t]['growth']['priorities'], 1))
    return f'<nav id="growth-priorities" class="priority-panel" aria-labelledby="priority-title"><h2 id="priority-title">What deserves your attention first</h2><ol class="priority-list">{items}</ol></nav>'


def action_cards(t):
    return ''.join(f'''<article class="card growth-action" id="move-{p['key']}"><div class="action-head"><div class="action-title"><span class="action-number" aria-hidden="true">{i}</span><h3>{e(p['title'])}</h3></div><span class="status-chip {CHIP[p['type']]}">{p['type']}</span></div>
<dl class="action-details"><div><dt>What we found</dt><dd>{e(p['found'])}</dd></div><div><dt>Why you should care</dt><dd>{e(p['why'])}</dd></div><div><dt>How it could help</dt><dd>{e(p['helps'])}</dd></div><div><dt>Greplio can</dt><dd>{e(p['greplio'])}</dd></div><div><dt>You confirm</dt><dd>{e(p['confirm'])}</dd></div></dl></article>''' for i, p in enumerate(R[t]['growth']['priorities'], 1))


def listed_services(t):
    info = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
    return [s['title'] for s in info.get('services') or [] if s.get('title')]


def website_services(t):
    return [x['name'] for x in R[t]['context']['website_services']]


def suggestions(t):
    names = listed_services(t) + [n for n in website_services(t) if n.lower() not in [x.lower() for x in listed_services(t)]]
    if names:
        return names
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


PHOTO_LIST = {
    'home_services': ['A finished job, before and after, with no customer details visible', 'You or your team at work', 'Your tools and vehicle'],
    'dental_health': ['Your reception as a new patient first sees it', 'A treatment room', 'Your clinicians, with their consent'],
    'restaurant': ['The dish people order most', 'The dining area at a busy and a quiet time', 'The entrance and where to queue or park'],
    'retail': ['The showroom as a visitor enters', 'The repair bench or trade-in desk, if you offer these', 'Popular items on display now'],
    'hotel': ['Each room type as it looks today', 'The entrance and lobby', 'The rooftop and dining areas you advertise'],
}
FRICTION = {'phone', 'contact'}


def draft_items(t, prefix):
    for item in AI[t].get('deliverables', {}).get('items') or []:
        if item['title'].lower().startswith(prefix):
            return clean(item['text'])
    return None


def card(title, chip, body):
    return f'''<article class="card prepared-card"><div class="prepared-head"><h3>{e(title)}</h3><span class="status-chip status-attention">{e(chip)}</span></div>{body}</article>'''


def drafts_cards(t):
    ctx, info = R[t]['context'], reports[t]
    cards = []
    if not R[t]['operating']['eligible']:
        cards.append(card('Operating status checklist', 'Answer these first', '<ol><li>Are you trading today?</li><li>Does the number on your listing reach you? Call it from another phone.</li><li>Do you manage this Google profile?</li><li>If you have closed, mark the listing as permanently closed.</li></ol>'))
        cards.append(card('Reply to the closure reviews', 'Use only if you are open', f'<p class="draft-text">Thank you for letting us know. We are open. Please reach us on {e(fmt_phone(info["phone"]))}; if you could not get through, we would like to hear from you.</p><p>Check that the number works before posting this.</p>'))
        return cards
    # Licensed trades are not claimed until the owner confirms them.
    trade = R[t]['business']['vertical'] == R['handyman']['business']['vertical'] and not listed_services(t)
    post = draft_items(t, 'post')
    if trade:
        post = 'Need a repair or a job done around your home in New York City? Tell us what needs doing and where you are. Call us, or send a message through the contact page on our website.'
    if post:
        cards.append(card('Google post draft', 'Add confirmed services before using' if trade else 'Names services from your website · confirm each', f'<p class="draft-text">{e(post)}</p><p>Not published. Edit anything that is no longer current.</p>'))
    reply, target = draft_items(t, 'reply'), ctx.get('reply_target')
    if reply and target:
        quote = re.sub(r'\s+', ' ', target['text']).strip()
        quote = quote if len(quote) <= 220 else quote[:220].rsplit(' ', 1)[0] + '…'
        cards.append(card('Reply to a real review', f'{target["stars"]} star{"" if target["stars"] == 1 else "s"} · {day(target["date"].replace(" +", "+").replace(" ", "T"))}', f'<p class="micro">The review said: “{e(quote)}”</p><p class="draft-text">{e(reply)}</p><p>Not posted. Check the facts before using it.</p>'))
    description = next((i for i in AI[t].get('description', {}).get('items') or [] if len(i['text']) > 80), None)
    if description:
        # A profile description carries no prices or promotions and fits Google's 750 characters.
        kept = ''
        site = ' '.join(p['text'] for p in WEB.get(t, {}).get('pages') or [])
        for sentence in re.split(r'(?<=[.!?])\s+', clean(PUBLISHABLE[t])):
            unsupported = any(re.search(p, sentence, re.I) and not re.search(p, site, re.I) for p in SERVICE_TERMS.get(R[t]['business']['vertical'], {}).values())
            if not unsupported and not re.search(r'\$\d|\d%|discount|guarantee|no charge|@|https?:|www\.|\d{3}\D{0,2}\d{3}\D?\d{4}|degree|university', sentence, re.I) and len(kept) + len(sentence) < 750:
                kept += sentence + ' '
        named = [] if trade else website_services(t)
        if trade:
            kept = 'We are a handyman business serving New York City, including the Upper West Side. Call us, or send a message through our website, to describe the job you need done.'
        if named and not any(n.lower().split()[0] in kept.lower() for n in named):
            kept += 'Services include ' + ', '.join(n[0].lower() + n[1:] if n[1].islower() and n != 'Invisalign' else n for n in named) + '.'
        cards.append(card('Description draft', 'Add confirmed services before using' if trade else 'Includes unconfirmed services · confirm each', f'<p class="draft-text">{e(kept.strip())}</p>'))
    subjects = PHOTO_LIST.get(R[t]['business']['vertical'])
    if subjects:
        cards.append(card('Real photos worth taking', 'Checklist', '<ul>' + ''.join(f'<li>{e(x)}</li>' for x in subjects) + '</ul><p>Your current photos were not assessed, so keep any that already show these.</p>'))
    return cards


def review_summary(t):
    ri = R[t]['review_intelligence']
    if not ri['inspected']:
        return ''
    theme = lambda x: f'<li>{e(x["theme"].capitalize())}: {x["reviews"]} reviews, latest {e(x["latest"])}</li>'
    listed = lambda title, items: f'<h4>{e(title)}</h4><ul>' + ''.join(map(theme, items)) + '</ul>' if items else ''
    replies = (f'{ri["replied"]} of {ri["inspected"]} have a reply. {ri["recent_waiting"]} unanswered {"is" if ri["recent_waiting"] == 1 else "are"} under a week old and not overdue; {ri["overdue"]} {"is" if ri["overdue"] == 1 else "are"} older.')
    if ri['repeated_wording']:
        replies += ' Many replies open with the same words; a specific answer reads as more personal.'
    sensitive = ''.join(f'<li>{e(x["theme"].capitalize())}: mentioned in {x["reviews"]} review{"s" if x["reviews"] != 1 else ""}, latest {e(x["latest"])}. This is a guest or customer allegation, not a confirmed fact.</li>' for x in ri['sensitive'])
    none = '' if ri['recurring'] else '<p>No complaint point appeared in three or more of the lower-rated reviews inspected.</p>'
    listing = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
    topics = {k: v for k, v in (listing.get('place_topics') or {}).items() if re.search(r'bed ?bug|roach|mice|mold|theft|unsafe', k, re.I)}
    if topics:
        sensitive += ''.join(f'<li>Google\u2019s listing topics include \u201c{e(k)}\u201d ({v} mentions). A topic label is not proof; read those reviews.</li>' for k, v in topics.items())
    scope = f'{ri["inspected"]} newest reviews, {e(ri["from"])} to {e(ri["to"])}' if ri['inspected'] > 1 else f'1 review, dated {e(ri["to"])}'
    return f'''<div class="card" id="review-themes"><h3>What the reviews we read actually say</h3><p>{scope}: {ri["high"]} rated 4–5 stars and {ri["low"]} rated 1–3. {e(replies)}</p>{listed("Praised most often", ri["praise"])}{listed("Raised repeatedly in lower-rated reviews", ri["recurring"])}{none}{listed("Mentioned once or twice", ri["isolated"][:3])}{"<h4>Needs a person to look</h4><ul>" + sensitive + "</ul>" if sensitive else ""}<p class="micro">Themes are matched from review wording in this sample only. They do not describe all your reviews.</p></div>'''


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
    ordered = sorted(scans.items(), key=lambda kv: not RELEVANCE[t][kv[0]]['commercial'])
    scans = dict(ordered)
    for i, (kw, scan) in enumerate(scans.items()):
        c, n = counts(scan), len(scan['points'])
        found = c['top3'] + c['top10'] + c['top20']
        meaning = ('This listing is in the first three in most sampled places.' if c['top3'] > n / 2 else
                   'In most sampled places, other listings appear in the first three, where customers see them first.' if found > n / 2 else
                   'In most sampled places, someone making this search would not find this listing in the first 20 results.')
        top = 'None in the top three.' if not c['top3'] else f'{c["top3"]} in the top three.'
        segs = ''.join(f'<span class="seg seg-{k}" style="width:{c[k] * 100 / n:g}%"></span>' for k in ['top3', 'top10', 'top20', 'none', 'unavailable'] if c[k])
        if not RELEVANCE[t][kw]['commercial']:
            meaning = 'Not counted as a weakness. ' + RELEVANCE[t][kw]['reason']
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
    if rows['services']['status'] != 'not_applicable' and R[t]['operating']['eligible']:
        services_block = f'''<div class="subsection-head"><p class="kicker">Your services</p><h2>{f'Your listing shows {len(offered)} services. Are they current?' if listed_services(t) else f'Your website or listing suggests {len(offered)} services to confirm.' if offered else 'Tell us which services you offer.'}</h2><p>Confirm which services you currently offer, so Greplio can prepare a more detailed Google profile for you.</p></div>
<div class="card service-builder" id="service-questionnaire"><div class="question-banner"><div><span class="card-kicker">One question for you</span><h3>Which services do you currently offer?</h3><p>Select only services you currently offer. Suggestions remain unconfirmed until you choose them.</p></div><span class="status-chip status-attention">None preselected</span></div>
<div class="service-columns"><fieldset><legend>Services you currently offer</legend><div class="service-group"><p class="service-group-label" id="suggestion-list-label">Suggestions from your public information <span>Unconfirmed until selected</span></p><div class="service-options" id="service-options" aria-labelledby="suggestion-list-label">{options}</div></div>
<div class="owner-provided-group"><p class="service-group-label">Owner-provided information</p><label class="service-option"><input id="other-service-toggle" type="checkbox" value="Other service"><span>I offer another service</span></label><div class="other-service-field"><label for="other-service-name">Name of the additional service</label><input id="other-service-name" type="text" maxlength="80" placeholder="Name of the service" disabled><p class="other-service-help">Included only when you enter a name. Prototype only; not saved or published.</p></div></div></fieldset>
<div class="preview-panel"><div class="preview-head"><div><span class="card-kicker">Greplio's proposed list</span><h3>Proposed services list</h3></div><span class="status-chip selection-status" id="selection-status">No services confirmed</span></div><p class="preview-intro" id="service-preview-intro"></p><div class="service-chips" id="service-preview-list" aria-live="polite"></div><p class="preview-summary" id="service-preview-summary" aria-live="polite"></p><p class="confirm-note"><span id="service-count">0 confirmed services</span> · Nothing is treated as a service you offer until you select it.</p></div></div></div>'''

    counted = relevant(t) or list(scans)
    comp = competitors(t)
    total = len(counted) * 100
    mine = sum(counts(scans[k])['top3'] for k in counted)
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
    other = R[t]['context']['website_numbers']['other_branch'] or {}
    dialable = sorted({fmt_phone(urllib.parse.unquote(x)) for x in web.get('tel_links', []) if phone_digits(urllib.parse.unquote(x)) not in other})
    text = ' '.join(p['text'] for p in web.get('pages', []))
    street = re.sub(r'\W', '', info['address'].split(',')[0].lower())
    site_address = 'Same street address shown' if records.get('address.website_match', {}).get('state') == 'PASS' else 'Not found on the pages opened'
    site_card = f'''<article class="card contact-card"><span class="status-chip status-fact">Observed on your website</span><h3 style="margin-top:12px;">Your website</h3><dl class="detail-list">{detail(site_address, ', '.join(dialable) or 'No tap-to-call number found', domain(info['website']))}</dl></article>''' if web.get('pages') else '''<article class="card contact-card"><span class="status-chip status-neutral">Not observed</span><h3 style="margin-top:12px;">Your website</h3><p>No website is listed in the public data, so nothing could be compared.</p></article>'''
    match = 'CONFLICT' if records['phone.website_match']['evidence_status'] == 'conflict' else records['phone.website_match']['state']
    contact_title = 'Make sure customers call the right number.' if match == 'CONFLICT' else 'Make sure customers can reach you.'
    contact_lede = {'PASS': 'Your Google listing number also appears on your website.', 'PARTIAL': 'Your listing number appears on your website along with other numbers. Check that customers can tell which to call.',
                    'CONFLICT': 'Your Google listing and website show different numbers. That can be correct, for example for another location or call tracking, so please confirm.'}.get(match, 'Your listing contact details could not be compared with a website.')

    actions = action_cards(t)
    branch_note = ('<p class="table-note">Your website also lists ' + e(', '.join(f'{fmt_phone(n)} for {label}' for n, label in other.items())) + '. That is another location, so it is not treated as a mismatch.</p>') if other else ''
    cta = terms = TERMS[t]

    services_card = '''<article class="card prepared-card"><div class="prepared-head"><h3>Proposed services list</h3><span class="status-chip status-attention">Draft · updates with your selections</span></div><p id="prepared-services-count">0 confirmed services. Select from the questionnaire to prepare this draft.</p><div class="service-chips" id="prepared-services-preview" aria-label="Proposed services from your shared questionnaire selections"></div><p class="note-small">This draft uses the same selection state as the “One question for you” checklist. Prototype answers are not saved or published.</p><a class="text-link" href="#service-questionnaire">Review the same selections →</a></article>
<article class="card prepared-card"><div class="prepared-head"><h3>Description from your selected services</h3><span class="status-chip status-attention" id="prepared-description-status">Not generated · select services</span></div><p class="draft-text" id="prepared-description">Select at least one service you currently offer to generate this draft. No unconfirmed suggestion is included by default.</p><p class="note-small" id="prepared-description-note">The draft will use only services you select in this prototype.</p></article>''' if rows['services']['status'] != 'not_applicable' else ''
    eligible = R[t]['operating']['eligible']
    request = card('Review-request message', 'Draft · ready to personalize', f'<p class="draft-text">Hi [name], thank you for choosing {e(name)}. If you have a moment, would you leave an honest Google review of your experience? [your Google review link]</p><p>Send it the same neutral way to every genuine customer. No incentives, screening or pressure.</p>')
    plan = ''.join(f'<li><strong>{e(p["title"])}.</strong> {e(p["confirm"])}</li>' for p in pr)
    prepared = f'''<div class="prepared-grid">{"".join(drafts_cards(t))}{services_card if eligible else ""}{request if eligible else ""}
{card("First-month plan", "Starts with your approval", f"<ol>{plan}<li><strong>Review what was published.</strong> Repeated monthly scans are planned, not yet active.</li></ol>")}</div>'''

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
        <p class="section1-plain">Each search was checked from 100 places around your listing. These are places searched, not customers or search volume.</p>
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
    <p class="table-note">Your rating and review count were observed {observed}; the other listings {ranked}. Top three means positions 1–3 in {len(counted)} relevant {'search' if len(counted) == 1 else 'searches'} × 100 sampled locations. Some listings shown may not be direct competitors.</p>{same_note}
    {review_summary(t)}<div class="factor-block"><h3>What customers weigh when choosing a local business</h3><div class="card table-shell"><table class="data-table factor-table"><caption class="sr-only">Six customer decision factors compared with the evidence in this report.</caption><thead><tr><th scope="col">What customers weigh</th><th scope="col">What we saw for you</th><th scope="col">Status</th></tr></thead><tbody>{factor_rows}</tbody></table></div>{source_note}</div>
  </div></section>
  <section id="be-contacted" aria-labelledby="contact-title"><div class="container">
    <div class="section-head"><p class="kicker">6 · Be contacted</p><h2 id="contact-title">{contact_title}</h2></div>
    <p class="section-lede">{contact_lede} Listing observed {observed}{f"; website observed {day(web['collected_at'])}" if web.get('pages') else ''}.</p>
    <div class="contact-grid"><article class="card contact-card"><span class="status-chip status-fact">Observed on your Google listing</span><h3 style="margin-top:12px;">Google listing</h3><dl class="detail-list">{detail(info['address'], fmt_phone(info['phone']), domain(info['website']))}</dl></article>{site_card}</div>{branch_note}
    <div class="confirm-card"><span class="status-chip status-attention">Needs your confirmation</span><h3 style="margin-top:12px;">What Greplio needs from you</h3><ul><li>Which phone number should customers use?</li><li>Is the address above current, and do customers visit it?</li><li>{'Are the listed opening hours, including holidays, correct?' if (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0].get('work_time') else 'What are your opening hours, including holidays?'}</li></ul><p>Once you confirm, Greplio can prepare corrected details for your approval. Nothing is published automatically.</p></div>
  </div></section>
  <section id="prepared-work" aria-labelledby="prepared-title"><div class="container">
    <div class="section-head"><p class="kicker">7 · Your action plan and prepared work</p><h2 id="prepared-title">Your next steps, with work prepared.</h2></div>
    <p class="section-lede">Each priority shows what was observed, why it matters and what still needs you. Nothing is published without your approval.</p>
    <div class="action-stack" id="growth-actions">{actions}</div>
    <div class="subsection-head"><p class="kicker">Prepared work</p><h2>{'Drafts ready for your review.' if eligible else 'Start with your operating status.'}</h2><p>These are drafts, not saved answers or published changes.</p></div>
    {prepared}
  </div></section>
'''
    legend = re.search(r'<ul class="ps-legend".*?</ul>', template, re.S).group(0)
    main = main.replace('<!--legend-->', legend)
    main = main.replace('<main id="main">', '<main id="main"><style>.service-options .service-option{max-width:100%}.service-options .service-option span{white-space:normal;overflow-wrap:anywhere;min-width:0}</style>')

    # Calculator and conversion section are the approved ones; only business statements change.
    closure = None if R[t]['operating']['eligible'] else R[t]['operating']['note']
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
        'Your Google listing and website show different contact details.': 'Customers need one reliable way to reach you.' if records['phone.website_match']['evidence_status'] != 'conflict' else 'Your listing and website show different numbers for this location.',
    }.items():
        assert old in tail, old
        tail = tail.replace(old, new)
    tail = re.sub(r'href="mailto:[^"]*"', 'href="mailto:?subject=' + re.sub(r'[^A-Za-z0-9]+', '%20', f'Business Growth Report {name}') + '&amp;body=' + BASE.replace(':', '%3A') + FILES[t] + '"', tail)

    if not info['website']:
        for old, new in {'The first website comparison is in this report.': 'No website was listed, so no website comparison was made.',
                         'Checks your hours and contact details, compares Google with your website': 'Checks your hours and contact details'}.items():
            tail = tail.replace(old, new)
    tail = adapt_tail(t, tail)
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
    page = adapt_terms(t, page)
    page = page.replace('website-derived suggestion', 'suggestion').replace('Website-derived suggestion', 'Suggestion').replace('website suggestion', 'suggestion').replace('possible services on your website', 'possible services in your public information')
    for leftover in ['Vlad', 'handyman', '72nd', '98th']:
        body = re.sub(r'<style.*?</style>', '', page, flags=re.S)
        at = body.lower().find(leftover.lower())
        assert at < 0 or leftover.lower() in (name + ' ' + json.dumps(comp) + json.dumps(R[t]['rows']) + ' '.join(scans)).lower(), (t, leftover, body[max(0, at - 150):at + 100])
    return page


def finish(page):
    """Counts match what was ticked, and no internal wording reaches the owner."""
    page = re.sub(r'\$\{selected\.length\} of \$\{websiteSuggestions\.length\}', '${websiteSelections.length} of ${websiteSuggestions.length}', page)
    for old, new in [('No unconfirmed website suggestion is included by default.', 'This version includes only the services you select.'),
                     ('No unconfirmed suggestion is included by default.', 'This version includes only the services you select.'),
                     (', awaiting approval', ''), ('Prototype only; not saved or published.', 'Nothing is saved or published from this page.'),
                     ('Prototype answers are not saved or published.', 'Your answers are not saved or published.'),
                     ('Prototype only: your selections are not saved or published.', 'Your selections are not saved or published.')]:
        page = page.replace(old, new)
    return page


def adapt_tail(t, tail):
    """Section 9 says only what this report actually contains."""
    eligible = R[t]['operating']['eligible']
    swaps = {}
    post, reply = draft_items(t, 'post'), draft_items(t, 'reply')
    swaps['Post drafts and photo requests work after you connect. Recurring content planning from questions and reviews is planned.'] = (
        'A first post draft and photo checklist are in this report. Publishing after you connect is built but not yet proven on a live profile. Recurring content planning is planned.' if post else
        'A photo checklist is in this report. Post drafts after you connect are built but not yet proven on a live profile. Recurring content planning is planned.' if eligible else
        'On hold until you confirm you are trading.')
    swaps['The request message is in this report. Reply drafts and complaint flags work after you connect. Recurring feedback analysis is planned. No review count or rating is promised.'] = (
        ('A request message, one reply draft and a review theme summary are in this report.' if reply else 'A request message and a review theme summary are in this report.') +
        ' Ongoing reply drafts after you connect are built but not yet proven on a live profile. No review count or rating is promised.' if eligible else
        'A review theme summary is in this report. No review requests are suggested until you confirm you are trading.')
    if not eligible:
        swaps['Gives you a neutral message to ask every genuine customer, drafts a personal reply to each review and flags sensitive complaints. Spotting recurring feedback comes later.'] = 'Once your status is confirmed, can prepare a neutral request and reply drafts for your approval.'
        swaps['Build trust with more genuine reviews'] = 'Reviews, once your status is confirmed'
        swaps['Draft in this report'] = 'Prepared after you confirm your facts'
        swaps['Message in this report. Routine is yours to run'] = 'On hold until you confirm you are trading'
        if not WEB.get(t, {}).get('pages'):
            swaps['Compared once in this report. Repeat checks planned'] = 'Needs a second public source, such as a website. Repeat checks planned'
    if not any(r['key'] == 'services' and r['status'] != 'not_applicable' for r in R[t]['rows']) or not eligible:
        swaps['The service and description drafts are in this report. Category suggestions work after you connect. You confirm every fact before anything is published.'] = 'Prepared after you confirm your facts. Nothing is published without your approval.'
    for old, new in swaps.items():
        if old in tail:
            tail = tail.replace(old, new)
        else:
            assert old.startswith(('Build trust', 'Gives you')) and old in tail, (t, old[:60])
    return tail


def adapt_terms(t, page):
    """Calculator and prompts speak of this business's unit of revenue."""
    unit, units = TERMS[t]['unit'], TERMS[t]['units']
    if unit == 'job':
        return page
    for old, new in [('What would one extra job mean?', f'What would one extra {unit} mean?'), ('how many extra jobs would cover', f'how many extra {units} would cover'),
                     ('additional jobs needed per month', f'additional {units} needed per month'), ('additional job needed per month', f'additional {unit} needed per month'),
                     ('per additional job (USD)', f'per additional {unit} (USD)'), ('for one additional job', f'for one additional {unit}'), ('each job contributes', f'each {unit} contributes'),
                     ('each additional job contributes', f'each additional {unit} contributes'), ('revenue per additional job', f'revenue per additional {unit}'), ('per additional job', f'per additional {unit}'),
                     ('Required jobs are calculated', f'Required {units} are calculated'), ('job revenue − direct job costs', 'revenue − direct cost'), ('0.99 jobs', f'0.99 {units}'),
                     ('Direct job costs must be lower than average job revenue', 'Direct cost must be lower than average revenue'),
                     ("additional job${jobs === 1 ? '' : 's'}", "additional ${jobs === 1 ? '" + unit + "' : '" + units + "'}"), ('after a job', 'after a visit'), ('ask about your job', 'ask for details')]:
        page = page.replace(old, new)
    leftover = re.search(r'.{40}\b(additional|extra) jobs?\b.{20}', page)
    assert not leftover, (t, leftover.group(0))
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
    page = re.sub(r'href="mailto:[^"]*"', 'href="mailto:?subject=Business%20Growth%20Report&amp;body=' + BASE.replace(':', '%3A') + FILES['handyman'] + '"', page)
    seen = day(WEB[t]['collected_at'])
    tv = day(max(s['observed_at'] for s in EXTRA[t].values()))
    for old, new in {'Your website was last observed on 20 December.': f'Your website was last observed on {seen}.',
                     'These three searches are a sample': 'These searches are a sample',
                     'People comparing prices did not see this listing in the first 20 results at any sampled place.': 'This search is about prices rather than hiring someone nearby, so it is not counted as a weakness.',
                     'observed 23 December 2026. These': f'observed December 23, 2026 (TV mounting: {tv}). These',
                     'This is the genuine 10×10 sample from 23 December 2026.': 'This is the genuine 10×10 sample from December 23, 2026. The totals include the price search “handyman rates”, which is not counted as a weakness.',
                     'Public data observed 23 December 2026 for': f'Google Maps rankings sampled December 23, 2026 (TV mounting: {tv}) for'}.items():
        assert old in page, old
        page = page.replace(old, new)
    page = page.replace('15 July 2026', 'July 15, 2026')
    page = page.replace(f'https://dev.greplio.com/{OLD}/photo-evidence.html', f'{BASE}details-handyman.html#photos')
    assert f'/{OLD}/' not in page
    page = page.replace('Observed December 23, 2026</span>', f'Public profile observed {day(C[t]["info"]["collected_at"])}; rankings December 23, 2026</span>')
    page = page.replace('href="#move-contact">See the contact check', 'href="#be-contacted">See the contact check')
    page = page.replace('Observed 23 December 2026', f'Profile observed {day(C[t]["info"]["collected_at"])}').replace('about 5 km', 'about 3.1 miles').replace('About 5 km', 'About 3.1 miles')

    # One list of the services the website names, unselected; every count follows it.
    named = website_services(t)
    page = once(page, r'(?<=aria-labelledby="suggestion-list-label">).*?(?=</div>)', ''.join(f'<label class="service-option"><input type="checkbox" value="{e(n)}"><span>{e(n)}</span></label>' for n in named))
    words = {'nine possible services': f'{len(named)} possible services', 'The nine website-derived suggestions': f'The {len(named)} website-derived suggestions', '· 9 suggestions.': f'· {len(named)} suggestions.'}
    for old, new in words.items():
        assert old in page, old
        page = page.replace(old, new)

    # One more genuine measurement, chosen from a service the website names.
    for kw, scan in EXTRA[t].items():
        c = counts(scan)
        found = c['top3'] + c['top10'] + c['top20']
        segs = ''.join(f'<span class="seg seg-{k}" style="width:{c[k]}%"></span>' for k in ['top3', 'top10', 'top20', 'none', 'unavailable'] if c[k])
        extra_card = f'''<article class="visibility-card"><div class="visibility-head"><h3>Someone searches “{e(kw)}”</h3><p><strong>Found in {found} of 100 locations.</strong> <span>{'None in the top three.' if not c['top3'] else f'{c["top3"]} in the top three.'}</span></p></div><div class="segmented-bar" role="img" aria-label="{e(kw)}: {c['top3']} positions 1 to 3, {c['top10']} positions 4 to 10, {c['top20']} positions 11 to 20, {c['none']} not found in the first 20, {c['unavailable']} unavailable">{segs}</div><p class="visibility-meaning">Your website names TV mounting. Confirm it is work you want before improving this.</p></article>'''
        stack = page.index('<div class="visibility-stack">')
        end = page.index('</article>', page.rindex('<article class="visibility-card"', stack, page.index('<div class="legend"', stack))) + len('</article>')
        page = page[:end] + extra_card + page[end:]
        page = once(page, r'(?=<button class="keyword-btn" type="button" data-keyword="handyman rates")', f'<button class="keyword-btn" type="button" data-keyword="{e(kw)}" aria-pressed="false">{e(kw[:1].upper() + kw[1:])}</button>')
        grid = {'keyword': kw, 'cells': [{'r': p['row'], 'c': p['column'], 'p': p['position'], **({'status': 'unavailable'} if p['status'] == 'provider_failure' else {})} for p in scan['points']]}
        page = once(page, r'(?<=const GRIDS = )\[.*?\](?=;\n)', json.dumps(json.loads(re.search(r'const GRIDS = (\[.*?\]);\n', page, re.S).group(1)) + [grid]).replace('<', '\\u003c'))
        sentence = f'{kw}: the listing appeared in {found} of 100 sampled locations, with {c["top3"]} in positions 1–3, {c["top10"]} in positions 4–10, {c["top20"]} in positions 11–20 and {c["unavailable"]} unavailable measurements.'
        page = once(page, r'(?<=const notes = \{)', f'\n        {json.dumps(kw)}: () => {json.dumps(sentence)},')

    for old, new in {'in three nearby Google Maps searches': 'in three nearby Google Maps searches (a fourth, for TV mounting, was added on December 24)',
                     'They are a genuine 10×10 sample, not customer impressions.': 'They are a genuine 10×10 sample, not customer impressions. The TV mounting search was measured separately on December 24, 2026.'}.items():
        assert old in page, old
        page = page.replace(old, new)

    drafts = f'<div class="prepared-grid">{"".join(drafts_cards(t))}</div>'
    page = once(page, r'(?=<div class="prepared-grid">)', drafts)
    page = once(page, r'(?=<div class="factor-block">)', review_summary(t))
    return adapt_vlad_tail(page)


def adapt_vlad_tail(page):
    at = page.index('<section id="monthly-management"')
    return page[:at] + adapt_tail('handyman', page[at:])


MOBILE = '<style id="v0232">.prepared-card{min-width:0}.prepared-card *{white-space:normal;min-width:0;overflow-wrap:anywhere}#review-themes{margin:20px 0;padding:18px;overflow-wrap:anywhere}@media(max-width:700px){.comparison-table .you-row{margin:0;padding:14px}}#review-themes h4{margin:12px 0 4px}@media(max-width:640px){.ps-overall{display:flex;flex-direction:column;align-items:center;text-align:center}.prepared-grid{grid-template-columns:1fr}.business-identity-text{overflow-wrap:anywhere}}</style></head>'
OUT.mkdir(parents=True, exist_ok=True)
for t in TYPES:
    (OUT / FILES[t]).write_text(finish(vlad() if t == 'handyman' else generic(t)).replace('</head>', MOBILE, 1))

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
                           'weak_searches': sum(1 for s in R[t]['growth']['searches'] if s['relevance']['commercial'] and s['top3'] * 2 < s['total']),
                           'relevant_searches': sum(1 for s in R[t]['growth']['searches'] if s['relevance']['commercial']), 'eligible': R[t]['operating']['eligible']}, 'sections': sections}
(STORE / 'claims0232.json').write_text(json.dumps(claims))
found = tinker('$o=[]; foreach(json_decode(file_get_contents(storage_path("app/private/profile-score/claims0232.json")), true) as $t=>$c){ $o[$t]=(new App\\Services\\ProfileOptimization\\Score\\Assessment\\ReportConsistency)->violations($c["facts"], $c["sections"]); } echo json_encode($o);')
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


def details(t):
    notes = {'photos': '<p>Your listing photos were not analyzed, so nothing here judges them.</p>', 'posts': post_note(t), 'website': web_note(t)}
    body = f'<p><a href="{BASE}{FILES[t]}">Back to your report</a></p>'
    for area in EVIDENCE:
        rows = [r for r in R[t]['records'] if r['area'] == area and (r['weight'] > 0 or r['state'] == 'NOT_APPLICABLE')]
        said = lambda r: re.sub(r'\b(the )?supplied (website )?(evidence|snippet)\b', 'what we could see', re.sub(r'\b([Tt]he) supplied ', r'\1 ', clean(r['explanation'])))
        body += f'<h2 id="{area}">{e(std["areas"][area]["title"])}</h2>{notes.get(area, "")}' + table(['Check', 'Result', 'What was seen'], [[e(r['label']), STATE[r['state']], e(said(r))] for r in rows])
    title = f'What we checked: {R[t]["context"]["name"]}'
    return doc(title, body).replace(f'<p><a href="{BASE}review.html">Review index</a></p>', '')


for t in TYPES:
    (OUT / f'details-{t}.html').write_text(details(t))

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

v22 = {t: load(f'r0231-{t}.json') for t in TYPES}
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
CROSS_HEAD = ['Business', 'Previous (02.3.1)', 'New public score', 'Public coverage', 'Public checks', 'Assessed', 'Unknown', 'Full availability', 'Connected-only', 'Owner-required']
pages['cross-business.html'] = ('Cross-business comparison', table(CROSS_HEAD, cross) + '''<h2>Why scores changed</h2><ul>
<li><strong>Rules:</strong> no weight changed. Another branch's phone number is left out; a retailer whose website names repairs or trade-ins is now assessed on services; unconfirmed operating status holds contact rows.</li>
<li><strong>Evidence:</strong> the same listing, website, review and post snapshot as 02.3.1. New ranking measurements were added for searches that match each business.</li>
<li><strong>No business improved.</strong> Nothing was changed on any profile.</li></ul>
<p>Coverage differs between businesses, so these scores are not a ranking of the businesses.</p>''')
pages['ai-results.html'] = ('AI assessment results', '<p>Each task has its own versioned draft instruction and grounding check. AI never sets weights or computes a score.</p>' + table(['Business', 'Tasks completed', 'Not run', 'Findings', 'Drafts', 'Rejected by grounding'], ai_lines)
                            + table(['Task', 'Checks it may assess'], [[e(x['title']), e(', '.join(x['checks']) or 'Drafts and explanations only')] for x in cfg['ai']['tasks'].values()]))
searched = [[e(TYPES[t]), e(x['keyword']), x['relevance']['intent'].replace('_', ' '), 'Yes' if x['relevance']['commercial'] else 'No', e(x['relevance']['reason']), x['found'], x['top3']] for t in TYPES for x in R[t]['growth']['searches']]
pages['factual-verification.html'] = ('Factual verification', '<h2>Search relevance</h2><p>Search demand was not measured; these are ranking scans only.</p>' + table(['Business', 'Search', 'Intent', 'Counted', 'Reason', 'Found of 100', 'Top three'], searched) + '<h2>Observations</h2>' + table(['Business', 'Listing observed', 'Website visited', 'Rankings sampled', 'Phone on website', 'Posts returned', 'Photos looked at'], [
    [e(TYPES[t]), day(C[t]['info']['collected_at']), day(WEB[t]['collected_at']) if WEB.get(t, {}).get('pages') else 'No website', day(max(s['observed_at'] for s in GRID[t].values())) if t in GRID else 'December 23–24, 2026',
     STATE[next(r['state'] for r in R[t]['records'] if r['check'] == 'phone.website_match')], len(items('posts', t)), f"{0} of {(listing[t].get('total_photos') or 0):,}"] for t in TYPES])
    + '<p>Vlad: the audited listing is 158 W 72nd St. The 254 W 98th St listing stays separate and ownership is not assumed. Listing number ends 2054; the website shows 646-504-3330; neither is called wrong. Listing hours show 24 hours every day while the website advertises emergency service; the owner must confirm.</p>')

links = [(f'{TYPES[t]} report (also the standalone HTML)', BASE + FILES[t]) for t in TYPES] + [('First 02.3.2 revision (not accepted)', access('design-final-candidate-02-3-2') + 'review.html'), ('Previous version (02.3.1)', 'https://dev.greplio.com/design-final-candidate-02-3-1/review.html'), ('Restricted earlier version 02.3', access('design-final-candidate-02-3') + 'review.html')] + [(pages[f][0], BASE + f) for f in pages] + [('Browser QA results', BASE + 'qa.json'), ('Cross-section consistency results', BASE + 'consistency.json'), ('Independent review results', BASE + 'independent-review.html'), ('Standalone HTML files (ZIP)', BASE + 'standalone-html.zip'), ('Automated test results', BASE + 'test-results.txt')]
shots = [f'{t}-{n}' for t in TYPES for n in ['1440', '1440-full', '768', '390', '390-full', '320', 'prepared-1440', 'prepared-390']]
before = table(['Area', 'Vlad 02.3.1', 'Vlad 02.3.2'], [[e(r['label']), e(next((('Needs verification' if x['display'] is None else str(x['display']) + '%') for x in v22['handyman']['rows'] if x['key'] == r['key']), 'Grouped, not shown alone')), e(r['value'])] for r in R['handyman']['rows']])
pages['before-after.html'] = ('Before and after (02.3.1 to 02.3.2)', before + table(CROSS_HEAD, cross))
links.append(('Before-and-after comparison', BASE + 'before-after.html'))
pages['review.html'] = ('FINAL-CANDIDATE-02.3.2 review index', '<p>Awaiting independent review and owner approval. Not accepted; not deployed to production.</p><ul>' + ''.join(f'<li>{e(a)}: <a href="{u}">{u}</a></li>' for a, u in links)
                        + ''.join(f'<li>Screenshot {s}: <a href="{BASE}screenshots/{s}.png">{BASE}screenshots/{s}.png</a></li>' for s in shots) + '</ul>')
for line in cross:
    print(line[:4], line[7])

for name, (title, content) in pages.items():
    (OUT / name).write_text(doc(title, content))
print(BASE + 'review.html')
