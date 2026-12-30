"""Greplio Business Growth Report renderer (approved 02.3.5 design).

Reads one report snapshot as JSON on stdin and writes {"html", "evidence", "claims"} as JSON.
It makes no network or database calls; every number comes from the snapshot.
"""
import datetime, html, json, pathlib, re, sys, urllib.parse

SNAP = json.load(sys.stdin)
T = 'report'

# Collected text must not be able to spell a placeholder the page fills in later.
e = lambda v: html.escape(str(v), quote=True).replace('__', '&#95;&#95;')
up = lambda v: int((v or 0) + 0.5 + 1e-9)


def day(value):
    d = datetime.datetime.fromisoformat(value.replace('Z', '+00:00')) if value else None
    return f'{d:%B} {d.day}, {d.year}' if d else 'date not recorded'


cfg = {'a': SNAP['std'], 's': SNAP['score_cfg']}
std, checks = SNAP['std'], SNAP['checks']
reports = {T: SNAP['report']}
R = {T: SNAP['result']}
AI = {T: SNAP['ai']}
C = {T: SNAP['collected']}
WEB = {T: SNAP['web'] or {}}
GRID = {T: SNAP['scans']}
RELEVANCE = {T: {x['keyword']: x['relevance'] for x in R[T]['growth']['searches']}}
GROUP = {T: {x['keyword']: x.get('group') for x in R[T]['growth']['searches']}}
relevant = lambda t: [k for k in GRID[t] if RELEVANCE[t].get(k, {}).get('commercial') and GROUP[t].get(k) not in ('confirm', 'price', 'excluded', 'research', 'brand')]
DEMAND = {T: SNAP['demand']}
DEMAND_META = {T: SNAP['demand_meta']}
TERMS = {T: SNAP['terms']}
SERVICE_TERMS = std['service_terms']
PUBLISHABLE = {T: SNAP['publishable']}
template = (pathlib.Path(__file__).parent / 'template.html').read_text()
CATEGORIES = {T: {'own': SNAP['own_categories']}}
DIRECT = {T: SNAP['direct_categories']}
SAMPLE_LIMIT = {T: SNAP['sample_limit']}


def once(page, pattern, replacement):
    page, n = re.subn(pattern, lambda m: replacement, page, flags=re.S)
    assert n == 1, (pattern[:80], n)
    return page


def clean(text):
    text = re.sub(r'\b([Aa])n (?=(?:observed|seen)\b)', r'\1 ', (text or '').replace(' as null', ' with no hours listed'))
    text = re.sub(r'\s*without substantiation in the evidence', '', text or '')
    text = re.sub(r'\b([Tt]he) unverified\b', r'\1', text).replace('unverified superlative', 'superlative')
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
        if row['key'] in ANCHOR and row['status'] != 'not_applicable' and (R[t]['operating']['eligible'] or row['key'] in ('reviews', 'phone', 'address')) and not (ANCHOR[row['key']] == 'service-questionnaire' and next(r for r in R[t]['rows'] if r['key'] == 'services')['status'] == 'not_applicable'):
            links.append(f'<a href="#{ANCHOR[row["key"]] if R[t]["operating"]["eligible"] or row["key"] != "reviews" else "prepared-work"}">See what is prepared</a>')
        if row['key'] in EVIDENCE:
            page, text = EVIDENCE[row['key']]
            links.append(f'<a href="__EVIDENCE__#{row["key"]}">{text}</a>')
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
    if shown is None:
        return '<div class="card ps-overall score-card" id="profile-score"><p><strong>Public profile optimization score</strong><br>Not enough public information to score yet.</p></div>'
    status = 'On hold: confirm you are open' if held else f'{band["label"]}{" (preliminary)" if preliminary else ""}'
    note = ('Listing details only. It cannot show whether you are open.' if held else 'How complete your public profile is. Not where you rank.')
    return f'''<div class="card ps-overall score-card" id="profile-score">
        <div class="ps-ring" role="img" aria-label="{shown} percent{", preliminary" if preliminary else ""}" style="background:radial-gradient(closest-side,#fff 76%,transparent 78% 100%),conic-gradient({color} {shown}%,#E5E7EB 0)"><span style="color:{text}">{shown}%</span></div>
        <div><p class="score-name">Public profile optimization score</p><p class="ps-status" style="color:{text}">{status}</p><p class="score-note">{e(note)} <a href="#score-method">How it is calculated</a></p></div>
      </div>'''


STATE = {'PASS': 'Met', 'PARTIAL': 'Partly met', 'FAIL': 'Not met', 'UNKNOWN': 'Not verified', 'NOT_APPLICABLE': 'Does not apply'}


def method(t):
    parts = ''.join(f'<h3>{i}. {e(std["areas"][k]["title"])}</h3><ul>' + ''.join(f'<li><strong>{STATE[r["state"]]}</strong> · {e(r["label"])}</li>' for r in R[t]['records'] if r['area'] == k and r['weight'] > 0) + '</ul>'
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


def share(n, total):
    pct = n * 100 / total
    return f'{pct:.2f}%' if 0 < pct < 1 else f'{pct:.1f}%' if 99 < pct < 100 else f'{up(pct)}%'


def competitors(t):
    seen = {}
    for keyword in relevant(t) or list(GRID[t]):
        scan = GRID[t][keyword]
        for c in scan['competitors']:
            key = c.get('place_id') or c['name']
            row = seen.setdefault(key, {'name': c['name'], 'address': c.get('address'), 'rating': c.get('rating'), 'reviews': c.get('review_count'), 'category': c.get('category'), 'top3': 0})
            row['top3'] += c.get('top_three_cells', 0)
    # Listings sharing this business's website, or its address and name, are reported separately.
    ours = {(x['name'], x['address']) for x in R[t]['related_listings']}
    return sorted((r for r in seen.values() if (r['name'], r['address']) not in ours), key=lambda r: -r['top3'])


CHIP = {'Measured gap': 'status-fact', 'Needs confirmation': 'status-attention', 'Opportunity to explore': 'status-neutral', 'Maintenance': 'status-positive'}


def nav(t):
    items = ''.join(f'''<li><a href="#move-{p['key']}"><span class="priority-index" aria-hidden="true">{i}</span><span class="priority-copy"><strong>{e(p['title'])}</strong> <em>{e(p['why'])}</em></span></a></li>''' for i, p in enumerate(R[t]['growth']['priorities'], 1))
    return f'<nav id="growth-priorities" class="priority-panel" aria-labelledby="priority-title"><h2 id="priority-title">{'Your three most important growth opportunities' if len(R[t]['growth']['priorities']) == 3 and R[t]['operating']['eligible'] else 'What deserves your attention first'}</h2><ol class="priority-list">{items}</ol></nav>'


def action_cards(t):
    return ''.join(f'''<article class="card growth-action" id="move-{p['key']}"><div class="action-head"><div class="action-title"><span class="action-number" aria-hidden="true">{i}</span><h3>{e(p['title'])}</h3></div><span class="status-chip {CHIP[p['type']]}">{p['type']}</span></div>
<dl class="action-details"><div><dt>What we found</dt><dd>{e(p['found'])}</dd></div><div><dt>Why you should care</dt><dd>{e(p['why'])}</dd></div><div><dt>How it could help</dt><dd>{e(p['helps'])}</dd></div><div><dt>Greplio’s part</dt><dd>{e(p['greplio'])}</dd></div><div><dt>You confirm</dt><dd>{e(p['confirm'])}</dd></div></dl></article>''' for i, p in enumerate(R[t]['growth']['priorities'], 1))


def listed_services(t):
    info = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
    return [s['title'] for s in info.get('services') or [] if s.get('title')]


def website_services(t):
    return [x['name'] for x in R[t]['context']['website_services']]


def suggestions(t):
    names = listed_services(t) + [n for n in website_services(t) if n.lower() not in [x.lower() for x in listed_services(t)]]
    # A hotel's or animal practice's own description names amenities and services its website may not.
    if R[t]['business']['vertical'] in ('hotel', 'veterinary'):
        said = (((C[t]['info'].get('items') or [{}])[0]).get('items') or [{}])[0].get('description') or ''
        names += [n for n, pattern in SERVICE_TERMS.get(R[t]['business']['vertical'], {}).items() if n not in names and re.search(pattern, said, re.I)]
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
    'veterinary': ['Your reception as a pet owner first sees it', 'An exam room', 'Your team caring for an animal, with the owner’s consent'],
    'dental_health': ['Your reception as a new patient first sees it', 'A treatment room', 'Your clinicians, with their consent'],
    'restaurant': ['The dish people order most', 'The dining area at a busy and a quiet time', 'The entrance and where to queue or park'],
    'retail': ['The showroom as a visitor enters', 'The repair bench or trade-in desk, if you offer these', 'Popular items on display now'],
    'hotel': ['Each room type as it looks today', 'The entrance and lobby', 'The rooftop and dining areas you advertise'],
}
FRICTION = {'phone', 'contact'}


def draft_items(t, prefix):
    for item in AI[t].get('deliverables', {}).get('items') or []:
        if item['title'].lower().startswith(prefix):
            text = re.sub(r'Next step: (\w)', lambda m: m.group(1).upper(), clean(item['text']))
            # A draft written from website and review text never carries a link or contact detail.
            return None if re.search(r'https?:|www\.|\S+@\S+|\d{3}\D{0,2}\d{3}\D?\d{4}', text) else text
    return None


COPY = '<p><button type="button" class="copy-draft">Copy text</button></p>'


def website_only(t, text):
    """Services this text names that only the website mentions: suggestions, not listing facts."""
    info = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
    published = ' '.join([info.get('description') or '', *CATEGORIES[t]['own'], *listed_services(t)]).lower()
    said = text.lower()
    patterns = SERVICE_TERMS.get(R[t]['business']['vertical'], {})
    found = []
    for name in website_services(t):
        # Wording drafts use that the collection patterns do not.
        pattern = {'Buying and trade-ins': r'trad(e|ing)|we buy|selling', 'Restaurant and dining': r'restaurant|dining|\bmeal', 'Rooftop lounge': r'rooftop'}.get(name) or patterns.get(name) or r'\b' + re.escape(name.lower().split(' and ')[0]) + r'\b'
        if re.search(pattern, said, re.I) and not re.search(pattern, published, re.I):
            found.append(name)
    return found


def named_services(t, text):
    """Every questionnaire suggestion this draft names, whether the listing or only the website mentions it."""
    patterns = SERVICE_TERMS.get(R[t]['business']['vertical'], {})
    extra = {'Buying and trade-ins': r'trad(e|ing)|we buy|selling', 'Restaurant and dining': r'restaurant|dining|\bmeal', 'Rooftop lounge': r'rooftop', 'Instrument repairs': r'repair', 'Emergency dentistry': r'emergenc', 'Gear advice by phone': r'gear advice'}
    return [n for n in suggestions(t) if re.search(extra.get(n) or patterns.get(n) or r'\b' + re.escape(n.lower().split(' and ')[0]) + r'\b', text, re.I)]


# Statements about terms of service that only the owner can vouch for.
CLAIMS = {'insurance': r'insurance', 'financing or payment plans': r'financing|payment plan', 'same-day, emergency or 24-hour availability': r'same[- ]day|emergenc|24[ /-]?(hour|7)',
          'walk-ins or appointment times': r'walk[- ]?ins?|(online|evening|weekend|saturday) appointments?|appointments? available', 'new patients': r'new patients', 'free consultations or estimates': r'free (consultation|estimate|exam)'}


def claims_in(text):
    return [name for name, pattern in CLAIMS.items() if re.search(pattern, text or '', re.I)]


def confirm_gate(names, claims=()):
    if not names and not claims:
        return '', COPY
    said = ([f'we currently offer: {", ".join(names)}'] if names else []) + ([f'what it says is true today about: {", ".join(claims)}'] if claims else [])
    return (f'<p class="confirm-first"><label><input type="checkbox" class="confirm-draft" data-services="{e(json.dumps(names))}"{" data-claims" if claims else ""}> I confirm {e("; and ".join(said))}</label></p>',
            '<p><button type="button" class="copy-draft" disabled>Copy text</button></p>')


def card(title, chip, body):
    return f'''<article class="card prepared-card"><div class="prepared-head"><h3>{e(title)}</h3><span class="status-chip status-attention">{e(chip)}</span></div>{body}</article>'''


def drafts_cards(t):
    ctx, info = R[t]['context'], reports[t]
    cards = []
    if not R[t]['operating']['eligible']:
        cards.append(card('Operating status checklist', 'Answer these first', '<ol><li>Are you open for business today?</li><li>Does the number on your listing reach you? Call it from another phone.</li><li>Do you manage this Google profile?</li><li>If you have closed, mark the listing as permanently closed.</li></ol>'))
        return cards
    # Licensed trades are not claimed until the owner confirms them.
    trade = R[t]['business']['vertical'] == 'home_services' and not listed_services(t)
    post = draft_items(t, 'post')
    if trade:
        post = f'Need a repair or a job done around your home in {DEMAND_META[t]["city"]}? Tell us what needs doing and where you are. Call us' + (', or send a message through our website.' if reports[t]['website'] else '.')
    if post:
        check = [] if trade else named_services(t, post)
        claims = claims_in(post)
        gate, button = confirm_gate(check, claims)
        cards.append(card('Google post draft', 'Confirm before using' if claims else 'Names no specific service · check it, then copy' if trade else 'Confirm before using' if check else 'Check it, then copy', f'<p class="draft-text">{e(post)}</p>{gate}{button}<p class="micro">Not published.</p>'))
    reply, target = draft_items(t, 'reply'), ctx.get('reply_target')
    # A happy review is thanked, never met with an apology or a request to get in touch about a problem.
    if reply and target and target['stars'] >= 4 and re.search(r'sorry|apolog|contact us|look into|reach out', reply, re.I):
        reply = 'Thank you for the kind review. We are glad you enjoyed your visit and hope to see you again.'
    if reply and target:
        quote = re.sub(r'\s+', ' ', target['text']).strip()
        quote = quote if len(quote) <= 220 else quote[:220].rsplit(' ', 1)[0] + '…'
        cards.append(card('Reply to a real review', f'{target["stars"]} star{"" if target["stars"] == 1 else "s"} · {day(target["date"].replace(" +", "+").replace(" ", "T"))}', f'<p class="micro">The review said: “{e(quote)}”</p><p class="draft-text">{e(reply)}</p>{COPY}<p class="micro">Not posted. Check the facts before using it.</p>'))
    description = next((i for i in AI[t].get('description', {}).get('items') or [] if len(i['text']) > 80), None)
    if description:
        # A profile description carries no prices or promotions, fits Google's 750 characters
        # and states only what the listing itself publishes.
        kept = ''
        listing = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
        published = ' '.join([listing.get('description') or '', *CATEGORIES[t]['own'], *listed_services(t)])
        for sentence in re.split(r'(?<=[.!?])\s+', clean(PUBLISHABLE[t])):
            unsupported = any(re.search(p, sentence, re.I) and not re.search(p, published, re.I) for p in SERVICE_TERMS.get(R[t]['business']['vertical'], {}).values()) or website_only(t, sentence)
            if not unsupported and not re.search(r'\$\d|\d%|discount|guarantee|no charge|@|https?:|www\.|\b[\w-]+\.(com|net|org)\b|\d{3}\D{0,2}\d{3}\D?\d{4}|degree|university|office hours|\bhours are\b|[ap]\.m\.|monday|savings plan|financial assistance|financing', sentence, re.I) and len(kept) + len(sentence) < 750:
                kept += sentence + ' '
        if trade:
            kept = f'We are a local {(CATEGORIES[t]["own"] or ["home services"])[0].split("/")[0].lower()} business serving {DEMAND_META[t]["city"]}. Call us to describe the job you need done.'
        if kept.strip():
            later = [] if trade else [n for n in website_services(t) if n in website_only(t, ' '.join(website_services(t)))]
            check = [] if trade else named_services(t, kept)
            later = [n for n in later if n not in check]
            claims = claims_in(kept)
            gate, button = confirm_gate(check, claims)
            add = f'<p class="micro">Not in this draft: {e(", ".join(later[:6]))}. Tick the ones you offer and they appear in “Description from your selected services” below.</p>' if later else ''
            cards.append(card('Description draft', 'Confirm before using' if claims else 'Names no specific service · check it, then copy' if trade else 'Confirm before using' if check else 'From your listing and website · check each fact' if WEB[t].get('pages') else 'From your listing · check each fact', f'<p class="draft-text">{e(kept.strip())}</p>{gate}{button}{add}'))
    # A recommendation that promises wording shows it here.
    wanted = {p['key']: p for p in R[t]['growth']['priorities']}
    vertical = R[t]['business']['vertical']
    if 'products' in wanted:
        terms = [x if x.endswith('s') else x + 's' for x in re.findall(r'“(.*?)”', wanted['products']['found'])]
        picks = ''.join(f'<label><input type="checkbox" class="product-pick" value="{e(x)}"> We keep {e(x)} in stock</label>' for x in terms)
        cards.append(card('Product line to confirm', 'Confirm before using', f'<div class="confirm-first" id="product-picks">{picks}<p class="draft-text" aria-live="polite">Tick what you keep in stock.</p><p><button type="button" class="copy-draft" disabled>Copy text</button></p></div>'))
    if 'direct' in wanted:
        cards.append(card('Direct booking wording', 'Check it, then copy', f'<p class="draft-text">Book directly on our website to see our rooms and current rates. Questions about your stay? Call us.</p>{COPY}<p class="micro">Add a direct-booking benefit only if you really give it.</p>'))
    if 'opportunity' in wanted:
        hotel = vertical == 'hotel'
        gate, button = confirm_gate(['Meetings and events' if hotel else 'Catering'])
        text = f'Planning {"a meeting or an event" if hotel else "food for a group"}? Tell us the date, the number of people and what you need, and we will reply with what we can offer.'
        cards.append(card('Event inquiry wording' if hotel else 'Catering inquiry wording', 'Confirm before using', f'<p class="draft-text">{e(text)}</p>{gate}{button}'))
    subjects = PHOTO_LIST.get(R[t]['business']['vertical'])
    # The repair bench is a music shop's picture; other shops get one that fits any of them.
    if subjects and R[t]['business']['vertical'] == 'retail' and not re.search(r'music|instrument|guitar', ' '.join(CATEGORIES[t]['own']), re.I):
        subjects = [subjects[0], 'Your team preparing an order or helping a customer, with their consent', subjects[2]]
    if subjects:
        cards.append(card('Real photos worth taking', 'Checklist', '<ul>' + ''.join(f'<li>{e(x)}</li>' for x in subjects) + '</ul><p>Your current photos were not assessed, so keep any that already show these.</p>'))
    return cards


def review_summary(t):
    ri = R[t]['review_intelligence']
    if not ri['inspected']:
        return ''
    theme = lambda x: f'<li>{e(x["theme"].capitalize())}: {x["reviews"]} review{"s" if x["reviews"] != 1 else ""}, latest {e(x["latest"])}</li>'
    listed = lambda title, items: f'<h4>{e(title)}</h4><ul>' + ''.join(map(theme, items)) + '</ul>' if items else ''
    replies = f'{ri["replied"]} of {ri["inspected"]} {"has" if ri["replied"] == 1 else "have"} a reply.'
    if ri['recent_waiting']:
        replies += f' {ri["recent_waiting"]} without a reply {"is" if ri["recent_waiting"] == 1 else "are"} less than a week old.'
    if ri['overdue']:
        replies += f' {ri["overdue"]} without a reply {"is" if ri["overdue"] == 1 else "are"} more than a week old.'
    if ri['repeated_wording']:
        replies += ' Many replies open with the same words; a specific answer reads as more personal.'
    sensitive = ''.join(f'<li>{e(x["theme"].capitalize())}: mentioned in {x["reviews"]} review{"s" if x["reviews"] != 1 else ""}, latest {e(x["latest"])}. This is a guest or customer allegation, not a confirmed fact.</li>' for x in ri['sensitive'])
    none = '' if ri['recurring'] else f'<p>{e(SAMPLE_LIMIT[t] or "No complaint point appeared in three or more of the lower-rated reviews inspected.")}</p>'
    listing = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
    topics = {k: v for k, v in (listing.get('place_topics') or {}).items() if re.search(r'bed ?bug|roach|mice|mold|theft|unsafe', k, re.I)}
    if topics:
        sensitive += ''.join(f'<li>Google\u2019s listing topics include \u201c{e(k)}\u201d ({v} mentions). A topic label is not proof; read those reviews.</li>' for k, v in topics.items())
    scope = f'{ri["inspected"]} newest reviews, {e(ri["from"])} to {e(ri["to"])}' if ri['inspected'] > 1 else f'1 review, dated {e(ri["to"])}'
    return f'''<div class="card" id="review-themes"><h3>What the reviews we read actually say</h3><p>{scope}: {ri["high"]} rated 4–5 stars and {ri["low"]} rated 1–3. {e(replies)}</p>{listed("Praised most often", ri["praise"])}{listed("Raised repeatedly in lower-rated reviews", ri["recurring"])}{none}{listed("Mentioned once or twice", ri["isolated"][:3])}{"<h4>Needs a person to look</h4><ul>" + sensitive + "</ul>" if sensitive else ""}<p class="micro">Matched from review wording in this sample only.</p></div>'''


def next_step(t, row):
    if row['group'] == 'confirm':
        return 'Confirm you offer this before it is treated as an opportunity.'
    if row['group'] == 'price':
        return 'People comparing prices. State your pricing clearly if you can.'
    if not R[t]['operating']['eligible'] and (row['total'] is None or row['top3'] * 2 < row['total']):
        return 'Confirm you are open before working on this.'
    if row['total'] is None:
        return 'The map check did not return a usable result.' if row['keyword'] in (SNAP.get('unavailable') or []) else 'Not yet checked on the map.'
    if (row.get('related_top3') or 0) * 2 >= row['total']:
        return 'A related listing at your address already appears here. If you manage it, keep it accurate.'
    if row['top3'] * 2 >= row['total']:
        return 'You show well here. Keep it that way.'
    lead = {'emergency': 'State your emergency availability, if you offer it. ', 'repair': 'Say clearly which repairs you do. ',
            'installation': 'Say clearly what you install. '}.get(row['need'], '')
    if lead:
        return lead + 'Then measure again.'
    return ('Make clear you offer this, then measure again.' if row['need'] != 'general' else 'Improve your profile, then measure again. Distance counts too.')


def demand_rows(t):
    city = DEMAND_META[t]['city']
    # The searches with the most demand, then every search measured on the map.
    top = [r for r in DEMAND[t] if r['volume'] is not None][:6]
    rows = top + [r for r in DEMAND[t] if r['total'] is not None and r not in top]
    unconfirmed = [r for r in DEMAND[t] if r['group'] == 'confirm' and r not in rows][:2]
    return rows + unconfirmed, city


def demand_block(t):
    rows, city = demand_rows(t)
    if not rows:
        return ''
    body = ''
    for r in rows:
        volume = 'No reliable figure' if r['volume'] is None else f'About {r["volume"]:,}'
        if r['volume'] is not None and r['trend'] and r['trend'] != 'steady':
            volume += f' ({r["trend"]})'
        seen = ('Measurement unavailable' if r['keyword'] in (SNAP.get('unavailable') or []) else 'Not checked') if r['total'] is None else f'Top three at {r["top3"]} of {r["total"]} places'
        if r.get('related_top3'):
            seen += f'; a related listing at {r["related_top3"]}'
        body += f'<tr><td data-label="What people search"><strong>{e(r["keyword"])}</strong></td><td data-label="Searches a month in {e(city)}">{volume}</td><td data-label="Where you appear">{e(seen)}</td><td data-label="Next step">{e(next_step(t, r))}</td></tr>'
    return f'''<div id="search-demand"><div class="subsection-head"><p class="kicker">What customers search</p><h2>Which searches deserve your attention?</h2></div>
    <div class="card table-shell"><table class="data-table demand-table"><thead><tr><th scope="col">What people search</th><th scope="col">Searches a month in {e(city)}</th><th scope="col">Where you appear</th><th scope="col">Next step</th></tr></thead><tbody>{body}</tbody></table></div>
    <p class="table-note">Estimated searches for {e(city)}, collected {day(DEMAND_META[t]["collected_at"])} for the whole city, not only the area mapped below. Searches are not customers, and similar wordings can share one figure.</p></div>'''


US_STATES = ('al', 'ak', 'az', 'ar', 'ca', 'co', 'ct', 'de', 'fl', 'ga', 'hi', 'id', 'il', 'ia', 'ks', 'ky', 'la', 'me', 'md', 'ma', 'mi', 'mn', 'ms', 'mo', 'mt', 'ne', 'nv', 'nh', 'nj', 'nm', 'ny', 'nc', 'nd', 'oh', 'ok', 'or', 'pa', 'ri', 'sc', 'sd', 'tn', 'tx', 'ut', 'vt', 'va', 'wa', 'wv', 'wi', 'wy')


def intent(t, keyword):
    """Wordings of one intent share a key; the general "find one near me" search has the key "*"."""
    same = {'auto': 'car', 'automotive': 'car', 'bbq': 'barbecue', 'barbeque': 'barbecue', 'lodging': 'hotel', 'accommodation': 'hotel', 'accommodations': 'hotel'}
    stems = lambda text: {same.get(w, w)[:4] for w in re.findall(r'[^\W_]+', text.lower()) if w not in ('near', 'me', 'nearest', 'to', 'in', 'a', 'the', 'my', 'best', 'local', 'find', 'pro', 'professional', 'service', 'services', 'work', 'company')}
    place = stems(f"{DEMAND_META[t]['city'] or ''} {DEMAND_META[t].get('region') or ''}") | {s.lower()[:4] for s in US_STATES}
    words = stems(keyword) - place
    return ' '.join(sorted(words)) if words - stems((CATEGORIES[t]['own'] or [''])[0]) else '*'


SEARCH_FILLER = {'with', 'and', 'for', 'book', 'booking', 'order', 'near', 'me', 'nearest', 'to', 'in', 'a', 'the', 'my', 'best', 'local', 'find', 'shop', 'store', 'service', 'services', 'company'}


def plain(text):
    """One spelling for air conditioning."""
    return re.sub(r'\ba/c\b|\bair[ -]?condition\w*', ' ac ', text.lower())


def mentions(text, words):
    """Every meaningful word of the search, by its first letters, in one piece of published text."""
    have = [w[:4] for w in re.findall(r'[^\W_]+', plain(text))]
    want, span = {w[:4] for w in words}, len(words) + 3
    return bool(words) and any(want <= set(have[i:i + span]) for i in range(len(have)))


def next_action(t, r):
    """What this business's own listing and website already say about one search, and the step that follows."""
    city = {w.lower() for w in re.findall(r'[^\W_]+', f"{DEMAND_META[t]['city'] or ''} {DEMAND_META[t].get('region') or ''}")} | set(US_STATES)
    words = [w for w in re.findall(r'[^\W_]+', plain(r['keyword'])) if w not in SEARCH_FILLER and w not in city]
    if R[t]['business']['vertical'] in ('auto', 'automotive') or re.search(r'\bauto\b|\bcar\b', ' '.join(CATEGORIES[t]['own']), re.I):
        words = [w for w in words if w not in ('car', 'auto')] or words
    trade = {w[:4] for w in re.findall(r'[^\W_]+', plain(' '.join(CATEGORIES[t]['own'])))}
    named = [w for w in words if w[:4] not in trade] or words
    # "hotel with spa" asks about the spa, not about being a hotel.
    wanted = f'“{" ".join(named if re.search(r"\bwith\b", r["keyword"]) else words) or r["keyword"]}”'
    info = (((C[t]['info'].get('items') or [{}])[0]).get('items') or [{}])[0]
    listed = [x.get('title') or '' for x in (info.get('services') or [])] + [info.get('category') or '', info.get('description') or ''] + list(info.get('additional_categories') or [])
    pages = [f"{p.get('title') or ''} {p.get('text') or ''}" for p in WEB.get(t, {}).get('pages', [])]
    # Only name a Google field this kind of listing has.
    fields = {x['key']: x['status'] for x in R[t]['rows']}
    place = ('services' if fields.get('services') != 'not_applicable' else 'hotel details' if R[t]['business']['vertical'] == 'hotel'
             else 'products or description' if fields.get('products') != 'not_applicable' else 'description')
    # A shop may list both: goods are products, only work it does is a service.
    if R[t]['business']['vertical'] == 'retail' and not re.search(r'repair|lesson|rental|service|install|setup|trade', r['keyword'], re.I):
        place = 'products or description'
    # Google gives a hotel no services list to edit.
    if R[t]['business']['vertical'] == 'hotel':
        place = 'hotel details or description'
    on_profile = any(mentions(x, named) for x in listed)
    on_site = any(mentions(x, named) for x in pages)
    if not pages:
        unread = 'Your website could not be read, so check that it says the same.' if reports[t]['website'] else 'The public data lists no website; if you have one, check that it says the same.'
        step = f'Your profile mentions {wanted}. {unread}' if on_profile else f'The public profile data we received does not show {wanted}. If you offer it, check that it is listed in your Google {place}.'
    elif on_profile and on_site:
        step = ('Your profile and website already say what you are. Keep your hours, photos and reviews current, then ' + ('repeat this check.' if r['total'] is not None else 'check where you appear.') if intent(t, r['keyword']) == '*'
                else f'Your profile and website both mention {wanted}. Add a real photo that shows it, then ' + ('repeat this check to see whether your position changes.' if r['total'] is not None else 'check where you appear.'))
    elif on_site:
        step = f'Your website mentions {wanted}; the public profile data we received does not show it. Check your Google {place} and add it if it is missing.'
    elif on_profile:
        step = f'Your Google profile mentions {wanted}; the website pages opened do not. Give it a short section of its own.'
    else:
        step = f'We saw no mention of {wanted} in the public profile data or the website pages opened. If you offer it, describe it in both places.'
    if R[t]['business']['vertical'] == 'dental_health' and not re.search(r'\bdentists?\b|dental (clinic|office)', r['keyword'], re.I):
        step += f' Say on a page about {wanted} who provides it and how to ask for an appointment; confirm any insurance or availability claim first.'
    if re.search(r'emergency|urgent|24 ?hour|same day', r['keyword'], re.I):
        step += ' State when you take urgent requests.'
    elif re.search(r'\b(book|booking|reserv\w*|order)\b', r['keyword'], re.I):
        step += ' Make the direct way to book or order easy to find.'
    vertical = R[t]['business']['vertical']
    if vertical == 'veterinary' and intent(t, r['keyword']) != '*':
        step += ' Say which animals you see and how a pet owner books a visit.'
    if vertical == 'hotel' and re.search(r'last[- ]minute|tonight|same[- ]day', r['keyword'], re.I):
        return 'This is about when a guest books. If you accept same-day reservations, confirm it, then say so beside your booking button and in your description.'
    if vertical == 'hotel' and re.search(r'\brooms?\b|suites?', r['keyword'], re.I):
        step += ' Name each room type and show a current photo of it.'
    return step


def separate_listing(t, keyword):
    """A related business with its own listing answers some searches instead of this one."""
    words = {w[:4] for w in re.findall(r'[^\W_]+', keyword.lower()) if w not in SEARCH_FILLER}
    own = {w[:4] for w in re.findall(r'[^\W_]+', (reports[t]['name'] + ' ' + ' '.join(CATEGORIES[t]['own'])).lower())}
    for x in R[t]['related_listings']:
        if x['shares'] == 'address' and words - own and (words - own) <= {w[:4] for w in re.findall(r'[^\W_]+', x['name'].lower())}:
            return x['name']
    return None


def leading(t):
    """The searches that open the report, most valuable first."""
    rows = [r for r in DEMAND[t] if r['volume'] and r['group'] in ('customer', 'confirm') and (not r['total'] or (r.get('related_top3') or 0) * 2 < r['total'])]
    unique = {}
    for r in sorted(rows, key=lambda r: (r['total'] is None, -r['volume'])):
        unique.setdefault(intent(t, r['keyword']), r)
    weak = lambda r: r['total'] is not None and r['top3'] * 2 < r['total']
    value = lambda r: -r['volume'] * (1 - r['top3'] / r['total'] if r['total'] else 1)
    ranked = sorted(unique.items(), key=lambda kv: value(kv[1]))
    gaps = [r for k, r in ranked if r['group'] == 'customer' and weak(r) and k != '*']
    general = [r for k, r in ranked if k == '*' and weak(r)]
    fresh = [r for k, r in ranked if (r['group'] == 'confirm' and (weak(r) or not r['total'])) or (r['group'] == 'customer' and not r['total'])]
    strong = [r for k, r in ranked if r['total'] and not weak(r)]
    # A handful of searches a month does not lead while there is real demand to show.
    # Nor does a one-word product term ("bouquet") while fuller searches say what the person wants.
    # The business's own kind ("handyman", "hotel") is its core search, however it is worded.
    for test in (lambda r: r['volume'] >= 50, lambda r: ' ' in r['keyword'] or r in general):
        if sum(1 for r in gaps + general + fresh if test(r)) >= 2:
            gaps, general, fresh = ([r for r in items if test(r)] for items in (gaps, general, fresh))
    # With no measured gap, what was measured leads, so the headline's claim is visible under it.
    return (sorted(gaps[:3] + general[:1], key=value) + fresh)[:4] + strong[:1] if gaps or general else strong[:3] + fresh[:2]


def lead_gap(t):
    return next((r for r in leading(t) if r['group'] == 'customer' and r['total'] and r['top3'] * 2 < r['total']), None)


def opportunities(t):
    """Unmeasured searches are never called missing."""
    if R[t]['growth']['strategy']['key'] == 'status':
        return ''
    city = DEMAND_META[t]['city']
    weak = lambda r: r['total'] is not None and r['top3'] * 2 < r['total']
    chosen = leading(t)
    if not chosen:
        return ''
    cards = ''
    for r in chosen:
        points = (SNAP['scans'].get(r['keyword']) or {}).get('points', [])
        within = sum(1 for x in points if x['position'] is not None)
        measured = r['total'] is not None
        tried = r['keyword'] in (SNAP.get('unavailable') or [])
        if r['group'] == 'confirm':
            kind, tone = 'New opportunity · confirm first', 'status-attention'
        elif not measured:
            kind, tone = ('New opportunity · measurement unavailable' if tried else 'New opportunity · not measured yet'), 'status-neutral'
        elif not weak(r):
            kind, tone = 'Existing strength', 'status-positive'
        elif points and not within:
            kind, tone = 'Untapped search', 'status-fact'
        else:
            kind, tone = 'Visibility gap', 'status-fact'
        other = separate_listing(t, r['keyword'])
        if not measured:
            meaning = 'People search for this. The map check did not return a usable result, so your position is unknown.' if tried else 'People search for this. Where you appear has not been measured.'
        elif not weak(r):
            meaning = 'People see you here. This is worth protecting.'
        elif r['top3'] == 0:
            meaning = 'At none of the places checked were you among the first three results people see.'
        else:
            meaning = 'In much of the area, people see other businesses first.'
        if other:
            step = f'{other} has its own listing at your address. Decide which of the two should answer this search.'
        elif r['group'] == 'confirm':
            step = 'Confirm you offer it first.'
        elif measured and not weak(r):
            step = 'Keep these details accurate and measure again.'
        else:
            step = next_action(t, r)
        if measured:
            share_top = r['top3'] * 100 / r['total']
            seen = f'Top three at <strong>{r["top3"]} of {r["total"]}</strong> places'
            if points:
                seen += f' · in the first 20 at {within}' if within else ' · not in the first 20 at any of them'
            bar = f'<span class="opp-bar" role="img" aria-label="First three at {r["top3"]} of {r["total"]} places"><i style="width:{share_top:g}%"></i></span><p class="opp-seen">{seen}</p>'
        else:
            bar = f'<p class="opp-seen">{"Measurement unavailable" if tried else "Not yet measured on the map"}</p>'
        cards += f'<li><div class="opp-head"><h3>{e(r["keyword"][:1].upper() + r["keyword"][1:])}</h3><span class="status-chip {tone}">{kind}</span></div><p class="opp-volume"><strong>{r["volume"]:,}</strong> estimated monthly searches in {e(city)}</p>{bar}<p>{e(meaning)}</p><p class="opp-next"><strong>Next step:</strong> {e(step[:1].upper() + step[1:])}</p></li>'
    return f'''<div class="card snapshot" id="opportunity-snapshot"><h2>Where you could attract more customers</h2><ul>{cards}</ul><p class="micro">Green shows the measured places where you appear in the first three results; the pale track is every other place, where you may still appear lower. Searches are market estimates, not customers, and similar wordings can overlap. <a href="#be-discovered">See the measurements</a></p></div>'''


def lead(t):
    o, strategy = R[t]['overall'], R[t]['growth']['strategy']
    if strategy['key'] in ('discovery', 'mixed') and o['status'] != 'preliminary' and (o['display'] or 0) >= 80:
        return 'You already have a strong Google profile. Your next opportunity is helping more people discover what you offer.'
    return strategy['plan']


def related_block(t):
    items = R[t]['related_listings']
    if not items:
        return ''
    lines = ''
    for x in sorted(items, key=lambda x: -max(x['top3'].values()))[:3]:
        why = 'your website' if x['shares'] == 'website' else 'your address, part of your name and your website' if x.get('same_website') else 'your address and part of your name'
        kw, cells = max(x['top3'].items(), key=lambda kv: kv[1] / len(GRID[t][kv[0]]['points']))
        checked = len(GRID[t][kw]['points'])
        rated = f' Rated {x["rating"]} with {x["reviews"]:,} review{"" if x["reviews"] == 1 else "s"}.' if x.get('rating') and x.get('reviews') else ''
        lines += f'<li><strong>{e(x["name"])}</strong>, {e(x["address"] or "address not shown")}: shares {why}.{rated} Top three at {cells} of {checked} places for “{e(kw)}”.</li>'
    return f'''<div class="card" id="related-listings" style="padding:18px;margin-top:16px"><h3>Related listings, kept separate from competitors</h3><ul>{lines}</ul><p class="micro">Greplio does not assume who owns them and does not combine their results with yours.</p></div>'''


def when(value):
    try:
        return day(value.replace(' +', '+').replace(' ', 'T'))
    except ValueError:
        return value or 'Date not shown'


def eligible_now(t):
    return R[t]['operating']['eligible']


def spelled(n):
    return {9: 'nine', 25: 'twenty-five', 49: 'forty-nine', 81: 'eighty-one'}.get(n, str(n))


def side(points):
    return round(len(points) ** 0.5)


def coverage(t, scans):
    """The measured area in plain words. The grid is a square; its radius is the distance to each edge."""
    place = {'hotel': 'hotel', 'restaurant': 'restaurant'}.get(R[t]['business']['vertical'], 'business')
    if re.search(r'dent|veterinar|clinic', R[t]['business']['category'], re.I):
        place = 'practice'
    miles = lambda s: s['radius_meters'] * 0.000621371
    main = max({miles(s) for s in scans.values()}, key=lambda m: sum(miles(s) == m for s in scans.values()))
    sizes = sorted({len(s['points']) for s in scans.values()})
    checked = (f'We checked {spelled(sizes[0])} locations across your local area' if len(sizes) == 1 else
               f'We checked at least {spelled(sizes[0])} locations across your local area for each search, and up to {spelled(sizes[-1])} for searches that needed a closer look')
    text = (f'{checked}, in a square about {main * 2:.1f} miles across around your {place} '
            f'(about {main:.1f} miles north, south, east and west of it). They are samples, not all of your customers.')
    for m in sorted({miles(s) for s in scans.values()} - {main}):
        named = ', '.join(f'“{k}”' for k, s in scans.items() if miles(s) == m)
        text += f' For {named} the square reaches about {m:.1f} miles each way.'
    return text


def grow_block(t):
    """What Greplio would do about the opportunities above, in three lines, and the first way to start."""
    if not R[t]['operating']['eligible'] or R[t]['growth']['strategy']['key'] == 'status':
        return ''
    rows = sorted((r for r in DEMAND[t] if r['volume'] and r['total'] and r['group'] == 'customer'), key=lambda r: -r['volume'])
    r = lead_gap(t)
    if r:
        find = (f'People search “{r["keyword"]}” about {r["volume"]:,} times a month, and you are in the first three at {r["top3"]} of {r["total"]} places we checked. '
                'Greplio looks for searches like this and works out what your profile should say about them.')
    elif rows:
        r = rows[0]
        find = (f'You already show well for “{r["keyword"]}”: first three at {r["top3"]} of {r["total"]} places. '
                'The next step is finding further searches for work you confirm, while keeping what you have.')
    else:
        find = 'Greplio looks for the local searches that fit what you do and checks where you appear.'
    facts = for_you(t)
    fact = next((facts[k] for k in ('eviews', 'more reasons', 'reach') if k in facts), '')
    benefits = [
        ('Help more customers discover your business', find, 'The first check is in this report. Repeat checks are planned.'),
        ('Give customers more reasons to choose you', f'{fact} Greplio drafts review replies and posts for you to approve.'.strip(), 'Some drafts are in this report. Ongoing drafts after you connect are built but not yet proven on a live profile.'),
        ('Keep finding and acting on new opportunities', 'Searches, competitors and listings change after today’s fixes are done. Ongoing management is meant to watch for that and put the most useful next step first.', 'Planned.'),
    ]
    items = ''.join(f'<li><h3>{e(title)}</h3><p>{e(body)}</p><p class="micro">{e(when)}</p></li>' for title, body, when in benefits)
    return ('<div class="card grow" id="how-greplio-helps"><h2>How Greplio helps you grow</h2><ul>' + items + '</ul>'
            '<p><strong>Free today:</strong> an account that keeps this report, with its drafts and checklists, while its data is kept (about 30 days).</p>'
            '<p>This free report shows one point in time. The $99 a month AI Manager for ongoing work is not available to buy yet.</p>'
            '<form class="cta-form" method="post" action="__REGISTER__">__CSRF__<button type="submit" class="btn btn-register">Create my free Greplio account</button></form></div>')


def generic(t):
    info, rows = reports[t], {r['key']: r for r in R[t]['rows']}
    name, web, scans = info['name'], WEB.get(t, {}), GRID[t]
    records = {r['check']: r for r in R[t]['records']}
    observed = day(C[t]['info']['collected_at'])
    ranked = day(max(s['observed_at'] for s in scans.values()))
    center = R[t]['business'].get('address') or info['address']
    km = {s['radius_meters'] / 1000 for s in scans.values()}
    extent = f"About {next(iter(scans.values()))['radius_meters'] * 0.000621371:.1f} miles from center to each edge"
    pr = R[t]['growth']['priorities']

    cards, plain, buttons, grids = '', '', '', []
    demand_of = {r['keyword']: r['volume'] or 0 for r in R[t]['context']['demand']}
    ordered = sorted(scans.items(), key=lambda kv: (kv[0] not in relevant(t), -demand_of.get(kv[0], 0)))
    scans = {k: v for k, v in ordered if k in relevant(t) or GROUP[t].get(k) in ('confirm', 'price')} or dict(ordered)
    for i, (kw, scan) in enumerate(scans.items()):
        c, total = counts(scan), len(scan['points'])
        n = total - c['unavailable']
        found = c['top3'] + c['top10'] + c['top20']
        meaning = ''
        top = 'None in the top three.' if not c['top3'] else f'{c["top3"]} in the top three.'
        segs = ''.join(f'<span class="seg seg-{k}" style="width:{c[k] * 100 / total:g}%"></span>' for k in ['top3', 'top10', 'top20', 'none', 'unavailable'] if c[k])
        if not RELEVANCE[t][kw]['commercial']:
            meaning = 'Not counted as a weakness. ' + RELEVANCE[t][kw]['reason']
        related = next((x.get('related_top3') for x in R[t]['context']['visibility'] if x['keyword'] == kw), None)
        if related and related * 2 >= n and c['top3'] * 2 < n:
            meaning = f'Your related listing at the same address is in the first three at {related} of {n} places, so it is not one of your priorities.'
        if GROUP[t].get(kw) == 'confirm':
            meaning = 'You have not confirmed that you offer this, so it is not counted as a weakness.'
        cards += f'''<article class="visibility-card"><div class="visibility-head"><h3>Someone searches “{e(kw)}”</h3><p><strong>Found in {found} of {n} locations.</strong> <span>{top}</span>{f' <span>{c["unavailable"]} more could not be measured.</span>' if c['unavailable'] else ''}</p></div><div class="segmented-bar" role="img" aria-label="{e(kw)}: {c['top3']} positions 1 to 3, {c['top10']} positions 4 to 10, {c['top20']} positions 11 to 20, {c['none']} not found in the first 20, {c['unavailable']} unavailable">{segs}</div>{f'<p class="visibility-meaning">{meaning}</p>' if meaning else ''}</article>'''
        plain += f'<article class="ranking-plain-item"><h3>“{e(kw)}”</h3><p>Your listing appeared in the first 20 results in <strong>{found} of {n}</strong> sampled locations, and in the top three in <strong>{c["top3"]}</strong> of them.</p></article>'
        buttons += f'<button class="keyword-btn" type="button" data-keyword="{e(kw)}" aria-pressed="{str(i == 0).lower()}">{e(kw[:1].upper() + kw[1:]).replace("Tv ", "TV ").replace("Bbq ", "BBQ ")}</button>'
        grids.append({'keyword': kw, 'miles': f"{scan['radius_meters'] * 0.000621371:.1f}", 'cells': [{'r': p['row'], 'c': p['column'], 'p': p['position'], 'lat': p['lat'], 'lng': p['lng'], **({'status': 'unavailable'} if p['status'] == 'provider_failure' else {})} for p in scan['points']]})
    first = counts(next(iter(scans.values())))
    stats = ''.join(f'<li><span class="shape shape-{k}" aria-hidden="true"></span><strong id="stat-{k}">{first[k]}</strong> {label}</li>' for k, label in
                    [('top3', 'positions 1–3'), ('top10', 'positions 4–10'), ('top20', 'positions 11–20'), ('none', 'not found in first 20'), ('unavailable', 'unavailable measurements')])

    offered = suggestions(t)
    options = ''.join(f'<label class="service-option"><input type="checkbox" value="{e(s)}"><span>{e(s)}</span></label>' for s in offered)
    services_block = ''
    if rows['services']['status'] != 'not_applicable' and R[t]['operating']['eligible']:
        services_block = f'''<div class="subsection-head"><p class="kicker">{'Your services and amenities' if R[t]['business']['vertical'] == 'hotel' else 'Your services'}</p><h2>{f'Your listing shows {len(offered)} services. Are they current?' if listed_services(t) else f'Your website or listing suggests {len(offered)} services to confirm.' if offered else 'Tell us which services you offer.'}</h2><p>Confirm which services you currently offer, so Greplio can prepare a more detailed Google profile for you.</p></div>
<div class="card service-builder" id="service-questionnaire"><div class="question-banner"><div><span class="card-kicker">One question for you</span><h3>Which services do you currently offer?</h3><p>Select only services you currently offer. Suggestions remain unconfirmed until you choose them.</p></div><span class="status-chip status-attention">None preselected</span></div>
<div class="service-columns"><fieldset><legend>Services you currently offer</legend><div class="service-group"><p class="service-group-label" id="suggestion-list-label">Suggestions from your public information <span>Unconfirmed until selected</span></p><div class="service-options" id="service-options" aria-labelledby="suggestion-list-label">{options}</div></div>
<div class="owner-provided-group"><p class="service-group-label">Owner-provided information</p><label class="service-option"><input id="other-service-toggle" type="checkbox" value="Other service"><span>I offer another service</span></label><div class="other-service-field"><label for="other-service-name">Name of the additional service</label><input id="other-service-name" type="text" maxlength="80" placeholder="Name of the service" disabled><p class="other-service-help">Service names only, with no offers, phone numbers or links. Included only when you enter a name. Prototype only; not saved or published.</p></div></div></fieldset>
<div class="preview-panel"><div class="preview-head"><div><span class="card-kicker">Greplio's proposed list</span><h3>Proposed services list</h3></div><span class="status-chip selection-status" id="selection-status">No services confirmed</span></div><p class="preview-intro" id="service-preview-intro"></p><div class="service-chips" id="service-preview-list" aria-live="polite"></div><p class="preview-summary" id="service-preview-summary" aria-live="polite"></p><p class="confirm-note"><span id="service-count">0 confirmed services</span> · Nothing is treated as a service you offer until you select it.</p></div></div></div>'''

    if not R[t]['operating']['eligible']:
        services_block = '<p class="table-note">The services questions appear after you confirm you are open for business.</p>'

    counted = relevant(t) or list(scans)
    comp = competitors(t)
    # Only places that were actually checked can be counted, for this business and for the others alike.
    total = sum(len(scans[k]['points']) - counts(scans[k])['unavailable'] for k in counted)
    mine = sum(counts(scans[k])['top3'] for k in counted)
    line = lambda n, rating, reviews, top3, you=False: f'''<tr{' class="you-row"' if you else ''}><td data-label="Business"><span class="business-cell"><strong>{e(n)}</strong>{'<small>Your business</small>' if you else ''}</span></td><td data-label="Google rating">{e(rating if rating is not None else 'Not shown')}</td><td data-label="Reviews">{f'{reviews:,}' if reviews is not None else 'Not shown'}</td><td data-label="Top-three appearances"><span class="share-cell"><span class="share-value"><strong>{top3} of {total}</strong><span>{share(top3, total)}</span></span><span class="share-bar" role="img" aria-label="{e(n)}: {top3} of {total} top-three appearances"><span style="width:{min(100, top3 * 100 / total):.2f}%;background:{'#15803D' if top3 * 2 >= total else '#CA8A04' if top3 * 5 >= total else '#EA580C'}"></span></span></span></td></tr>'''
    others = [c for c in comp if (c['category'] or '') not in DIRECT[t] and c['top3']][:4]
    comp = [c for c in comp if (c['category'] or '') in DIRECT[t]][:5]
    listing = (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0]
    rating = (listing.get('rating') or {}).get('value', info['rating'])
    review_count = int((listing.get('rating') or {}).get('votes_count', info['reviews']) or 0)
    comparison = line(name, rating, review_count, mine, True) + ''.join(line(c['name'] + (f" · {c['address']}" if c['address'] and [x['name'] for x in comp].count(c['name']) > 1 else ''), c['rating'], c['reviews'], c['top3']) for c in comp)
    other_lines = ''.join(f'<li><strong>{e(c["name"])}</strong> · {e(c["category"] or "category not shown")} · in the first three {c["top3"]} of {total} times</li>' for c in others)
    other_block = f'<details class="card other-results"><summary>Other businesses appearing in these searches ({len(others)})</summary><p>They are listed under other categories, so they are not counted as direct competitors.</p><ul>{other_lines}</ul></details>' if others else ''
    same = [c for c in comp if c['name'].lower() == name.lower()]
    same_note = f'<p class="table-note">A listing with the same name appears in the comparison ({e(same[0]["address"] or "address not shown")}). It may be another location; ownership is not assumed and results are not combined.</p>' if same else ''

    status = lambda key, good: (('status-positive', 'Working for you') if rows[key]['display'] is not None and rows[key]['display'] >= good else
                                ('status-attention', 'Worth improving') if rows[key]['display'] is not None else ('status-neutral', 'Needs confirmation'))
    factors = [('Clear, complete information (hours, address, phone)', '32%', ' '.join([rows['phone']['found'], rows['hours']['found']]), ('status-attention', 'Needs confirmation') if rows['hours']['value'] in ('Needs confirmation', 'Needs verification') else status('phone', 90)),
               ('The most or best reviews', '30%', rows['reviews']['found'], status('reviews', 80)),
               ('Clear pricing or a deal/offer', '29%', 'This report did not check your published prices or offers.', ('status-neutral', 'Not checked')),
               ('The closest, or able to come to the customer’s home', '27%', rows['service_areas']['found'] if rows['service_areas']['status'] != 'not_applicable' else f"Customers come to you at {info['address']}. Distance was not compared.", ('status-neutral', 'Not checked' if rows['service_areas']['status'] == 'not_applicable' else 'Needs confirmation')),
               ('The best star rating', '27%', f'{rating} stars from {review_count:,} public review{"" if review_count == 1 else "s"}.' if rating else 'No rating was returned.', ('status-positive', 'Working for you') if rating and rating >= 4.5 else ('status-attention', 'Worth improving')),
               ('The best photos', '18%', rows['photos']['found'], status('photos', 80))]
    factor_rows = ''.join(f'<tr><td data-label="What customers weigh"><span class="business-cell"><strong>{e(a)}</strong><span class="micro">{b} put it in their top three</span></span></td><td data-label="What we saw for you">{e(c)}</td><td data-label="Status"><span class="status-chip {s[0]}">{s[1]}</span></td></tr>' for a, b, c, s in factors)
    source_note = re.search(r'<p class="table-note">Six of the eleven factors.*?</p>', template, re.S).group(0)

    detail = lambda a, p, w: f'<div class="detail-row"><dt>Address</dt><dd>{e(a)}</dd></div><div class="detail-row"><dt>Phone</dt><dd>{e(p)}</dd></div><div class="detail-row"><dt>Website</dt><dd>{e(w)}</dd></div>'
    other = R[t]['context']['website_numbers']['other_branch'] or {}
    dialable = sorted({fmt_phone(urllib.parse.unquote(x)) for x in web.get('tel_links', []) if phone_digits(urllib.parse.unquote(x)) not in other})
    text = ' '.join(p['text'] for p in web.get('pages', []))
    # A matched number is shown even when the call links lead elsewhere.
    listed_number = info.get('phone')
    if dialable and listed_number and records.get('phone.website_match', {}).get('state') == 'PASS' and phone_digits(listed_number) not in {phone_digits(n) for n in dialable}:
        dialable.append(f'{fmt_phone(listed_number)} (shown as text)')
    shown = sorted({fmt_phone(n) for n in re.findall(r'(?<!\d)\(?\d{3}\)?[ .-]?\d{3}[ .-]\d{4}(?!\d)', text) if phone_digits(n) not in other})
    street = re.sub(r'\W', '', info['address'].split(',')[0].lower())
    site_address = 'Same street address shown' if records.get('address.website_match', {}).get('state') == 'PASS' else R[t]['context'].get('website_street') or 'Not found on the pages opened'
    site_card = f'''<article class="card contact-card"><span class="status-chip status-fact">Observed on your website</span><h3 style="margin-top:12px;">Your website</h3><dl class="detail-list">{detail(site_address, ', '.join(dialable) or (f'{", ".join(shown)} shown as text; no tap-to-call link found on the pages opened' if shown else 'No phone number found on the pages opened'), domain(info['website']))}</dl></article>''' if web.get('pages') else '''<article class="card contact-card"><span class="status-chip status-neutral">Not observed</span><h3 style="margin-top:12px;">Your website</h3><p>The public data we received lists no website, so nothing could be compared. If you have one, add it to your profile.</p></article>''' if not info['website'] else '''<article class="card contact-card"><span class="status-chip status-neutral">Not checked</span><h3 style="margin-top:12px;">Your website</h3><p>Your website did not let our automated check read it, so nothing was compared. That does not mean customers cannot open it.</p></article>'''
    match = 'CONFLICT' if records['phone.website_match']['evidence_status'] == 'conflict' else records['phone.website_match']['state']
    contact_title = 'Make sure customers call the right number.' if match == 'CONFLICT' else 'Make sure customers can reach you.'
    contact_lede = {'PASS': 'Your Google listing number also appears on your website.', 'PARTIAL': 'Your listing number appears on your website along with other numbers. Check that customers can tell which to call.',
                    'CONFLICT': 'Your Google listing and website show different numbers. That can be correct, for example for another location or call tracking, so please confirm.'}.get(match, 'Your listing contact details could not be compared with a website.')

    bad = next((re.search(r'written as (\S+?),', n) for n in R[t]['context']['journey_notes'] if 'tap-to-call' in n), None)
    link_block = ''
    if bad:
        written = bad.group(1)
        fixed = '+1' + phone_digits(written)
        contact_title = 'One call link on your website needs fixing.'
        link_block = f'''<div class="confirm-card" id="call-link" role="note"><span class="status-chip status-attention">Fix this</span><h3 style="margin-top:12px;">Tapping one of your website’s phone numbers may not connect</h3><p>The number shown is right. The link behind it is written as <strong>tel:{e(written)}</strong>, which a phone may read as an international number. It should be <strong>tel:{fixed}</strong>.</p><p>Greplio gives you the exact correction and checks it again. You ask whoever maintains your website to change it.</p></div>'''
    site_matches = records.get('address.website_match', {}).get('state') == 'PASS'
    asks = []
    if match == 'CONFLICT':
        asks.append('Which number should callers use for this location?')
    elif match != 'PASS' and info['phone']:
        asks.append(f'Is {fmt_phone(info["phone"])} the number customers should call?')
    if not site_matches:
        asks.append('Is the address on your listing current, and do customers visit it?')
    if R[t]['related_listings'] and any(x['shares'] == 'website' or x.get('same_website') for x in R[t]['related_listings']):
        asks.append('Are the other listings that use your website yours?')
    if not (C[t]['info'].get('items') or [{}])[0].get('items', [{}])[0].get('work_time'):
        asks.append('What are your opening hours, including holidays?')
    elif re.search(r'may be (showing|holiday)|holiday hours may', rows['hours']['found']):
        asks.append('Your hours were read in a holiday week. Are your regular hours the same?')
    if match == 'PASS' and not bad:
        contact_title = 'Your phone number matches your website.' if eligible_now(t) else contact_title
    asked = ''.join(f'<li>{e(a)}</li>' for a in asks)
    ask_block = f'<div class="confirm-card"><span class="status-chip status-attention">Needs your confirmation</span><h3 style="margin-top:12px;">What Greplio needs from you</h3><ul>{asked}</ul><p>Nothing is published automatically.</p></div>' if asks else '<p class="table-note">Nothing needs your confirmation here.</p>'
    actions = action_cards(t)
    branch_note = ('<p class="table-note">Your website also lists ' + e(', '.join(f'{fmt_phone(n)} for {label}' for n, label in other.items())) + '. That is another location, so it is not treated as a mismatch.</p>') if other else ''
    cta = terms = TERMS[t]

    services_card = '''<article class="card prepared-card"><div class="prepared-head"><h3>Proposed services list</h3><span class="status-chip status-attention">Draft · updates with your selections</span></div><p id="prepared-services-count">0 confirmed services. Select from the questionnaire to prepare this draft.</p><div class="service-chips" id="prepared-services-preview" aria-label="Proposed services from your shared questionnaire selections"></div><p class="note-small">This draft uses the same selection state as the “One question for you” checklist. Prototype answers are not saved or published.</p><a class="text-link" href="#service-questionnaire">Review the same selections →</a></article>
<article class="card prepared-card"><div class="prepared-head"><h3>Description from your selected services</h3><span class="status-chip status-attention" id="prepared-description-status">Not generated · select services</span></div><p class="draft-text" id="prepared-description">Select at least one service you currently offer to generate this draft. No unconfirmed suggestion is included by default.</p><p><button type="button" class="copy-draft" data-needs-services disabled>Copy text</button></p><p class="note-small" id="prepared-description-note">The draft will use only services you select in this prototype.</p></article>''' if rows['services']['status'] != 'not_applicable' else ''
    eligible = R[t]['operating']['eligible']
    request = card('Review-request message', 'Draft · ready to personalize', f'<p class="draft-text">Hi [name], thank you for choosing {e(name)}. If you have a moment, would you leave an honest Google review of your experience? [your Google review link]</p><p>Send it the same neutral way to every genuine customer. No incentives, screening or pressure.</p>' + COPY)
    first = ['Confirm which Google listing is your main one.'] if R[t]['context'].get('main_listing_question') else []
    if next((r for r in R[t]['records'] if r['check'] == 'phone.click_to_call'), {}).get('state') == 'PARTIAL':
        first.append('Ask whoever maintains your website to correct the call link shown above.')
    plan = ''.join(f'<li>{x}</li>' for x in first + (['Answer the questions above, starting with whether you are open.', 'Call your listed number from another phone.', 'Correct or close the listing to match your answer.']
                   if not R[t]['operating']['eligible'] else ['Confirm your facts and services.', 'Read and approve the drafts.', 'Publish them on your Google profile and add your own photos.', 'Check the same searches again. Repeat checks are planned, not yet active.']))
    prepared = f'''<div class="prepared-grid">{"".join(drafts_cards(t))}{services_card if eligible else ""}{request if eligible else ""}
{card("First-month plan", "Starts with your approval", f"<ol>{plan}</ol>")}</div>'''

    main = f'''<main id="main">
  <section class="hero" id="growth-summary" aria-labelledby="growth-title">
    <div class="container">
      <div class="hero-top">
        <div class="business-identity" aria-label="Reported business"><span class="biz-avatar" aria-hidden="true">{e(name[:1])}</span><span class="business-identity-text"><strong>{e(name)}</strong><span>{e(info['address'])}</span><span>Public profile observed {observed}</span></span></div>
        <p class="kicker">1 · Your growth summary</p>
        <h1 id="growth-title">{e(R[t]['growth']['headline'])}</h1>
        <p class="strategy"><strong>Your goal: {e(R[t]['growth']['strategy']['goal'])}.</strong> {e(lead(t))}</p>
      </div>
      {opportunities(t)}
      {grow_block(t)}
      {nav(t)}
      {overall_card(t)}
      <div class="card ps-table-card">
        <p class="kicker">2 · The 19-area assessment</p>
        <h2 id="ps-table-title">What needs improvement, and why?</h2>
        <table class="ps-table" aria-labelledby="ps-table-title">
          <thead><tr><th scope="col">Evaluated element</th><th scope="col">Optimization score</th><th scope="col">What we found</th><th scope="col">Why it matters to customers</th><th scope="col">Recommended improvement</th></tr></thead>
          <tbody>
{table_rows(t)}
          </tbody>
        </table>
        <!--legend-->
        {method(t)}
      </div>
    </div>
  </section>
  <section id="be-discovered" aria-labelledby="discover-title"><div class="container">
    <div class="section-head"><p class="kicker">3 · Search demand and visibility</p><h2 id="discover-title">What are people searching for, and can they find you?</h2></div>
    <p class="section-lede">{e(R[t]['growth']['summary'])}</p>
    <div class="card opening-panel"><h3 id="visibility-title">How easily can customers find you on Google?</h3>
      <p class="section1-plain">{e(coverage(t, scans))} The first three results are what people see first.</p>
      <div class="visibility-stack">{cards}</div>
      {LEGEND}
      <p class="opening-method">{" and ".join(f"{n}×{n}" for n in sorted({side(s["points"]) for s in scans.values()}))} sample of places, not customers or traffic · observed {ranked}.</p>
    </div>
    <details class="card discover-card grid-details" id="coordinate-details" open><summary>See the detailed coordinate grid</summary>
      <div class="card-head"><div><span class="card-kicker">Sampled coordinate evidence</span><h3>Your position in the sampled coordinate grid</h3></div><span class="badge badge-fact">Coordinate grid · not a street map</span></div>
      <div class="keyword-controls" role="group" aria-label="Choose a search keyword">{buttons}</div>
      <div class="map-frame"><span class="map-north" aria-hidden="true">N ↑</span><span class="map-extent" aria-hidden="true">{extent}</span><svg id="coordinate-map" viewBox="0 0 600 440" role="img" aria-labelledby="map-title map-desc"><title id="map-title">Sampled coordinate grid around {e(center)}</title><desc id="map-desc"></desc><rect class="map-background" x="0" y="0" width="600" height="440"></rect><g id="map-grid" aria-hidden="true"></g><g id="map-center" aria-hidden="true"></g><g id="map-points"></g></svg></div>
      <ul class="map-stats" aria-label="Ranking categories">{stats}</ul><p class="map-summary" id="map-summary" aria-live="polite"></p>
      <p class="method-note">Numbered markers show observed positions 1–20. A red outline means not found within the first 20; a gray dashed outline means an unavailable measurement. This is a coordinate grid, not a street map.</p>
    </details>
    {demand_block(t)}
    {services_block}
  </div></section>
  <section id="be-chosen" aria-labelledby="chosen-title"><div class="container">
    <div class="section-head"><p class="kicker">4 · Competitors and customer trust</p><h2 id="chosen-title">Why might customers choose another business?</h2></div>
    <p class="section-lede">Your listing beside businesses doing the same kind of work that appeared most often in the first three.</p>
    <div class="card table-shell"><table class="data-table comparison-table"><caption class="sr-only">{e(name)} compared with five listings by rating, reviews and sampled top-three appearances</caption><thead><tr><th scope="col">Business</th><th scope="col">Google rating</th><th scope="col">Reviews</th><th scope="col">Top-three appearances</th></tr></thead><tbody>{comparison}</tbody></table></div>{other_block}{related_block(t)}
    <p class="table-note">Your rating and review count were observed {observed}; the other listings {'the same day' if ranked == observed else ranked}. Counted over {total} checked places across {len(counted)} relevant {'search' if len(counted) == 1 else 'searches'}.</p>{same_note}
    {review_summary(t)}<details class="factor-block"><summary>What customers weigh when choosing a local business</summary><div class="card table-shell"><table class="data-table factor-table"><caption class="sr-only">Six customer decision factors compared with the evidence in this report.</caption><thead><tr><th scope="col">What customers weigh</th><th scope="col">What we saw for you</th><th scope="col">Status</th></tr></thead><tbody>{factor_rows}</tbody></table></div>{source_note}</details>
  </div></section>
  <section id="be-contacted" aria-labelledby="contact-title"><div class="container">
    <div class="section-head"><p class="kicker">5 · Contact and conversion</p><h2 id="contact-title">{contact_title}</h2></div>
    <p class="section-lede">{contact_lede} Listing observed {observed}{f"; website observed {day(web['collected_at'])}" if web.get('pages') else ''}.</p>
    <div class="contact-grid"><article class="card contact-card"><span class="status-chip status-fact">Observed on your Google listing</span><h3 style="margin-top:12px;">Google listing</h3><dl class="detail-list">{detail(info['address'], fmt_phone(info['phone']), domain(info['website']))}</dl></article>{site_card}</div>{branch_note}{link_block}
    {ask_block}
  </div></section>
  <section id="prepared-work" aria-labelledby="prepared-title"><div class="container">
    <div class="section-head"><p class="kicker">6 · Your action plan and prepared work</p><h2 id="prepared-title">What will Greplio actually do for you?</h2></div>
    <p class="section-lede">Nothing is published without your approval.</p>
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
    main = main.replace('<h1 id="growth-title">', banner + '<h1 id="growth-title">', 1)
    tail = template[template.index('<section id="monthly-management"'):template.index('</main>')]
    tail = tail.replace('8 · What it could mean for you', '7 · What it could mean for you').replace('9 · ', '8 · ')
    found_first = next(iter(scans.items()))
    best = min(((k, v) for k, v in scans.items() if k in (relevant(t) or list(scans))), key=lambda kv: counts(kv[1])['top3'] / len(kv[1]['points']))
    c1 = counts(best[1])
    gap = lead_gap(t)
    missed = (gap['keyword'], gap['top3'], gap['total']) if gap else (best[0], c1['top3'], len(best[1]['points'])) if c1['top3'] * 2 < len(best[1]['points']) else None
    for old, new in {
        'Nearby customers can only choose you if you show up. Your listing was found in 95 of 100 sampled locations for “handyman plumber”, but in 12 for “handyman services”.': f'Nearby customers can only choose you if you show up. {(f'For “{e(missed[0])}”, your listing was in the first three at {missed[1]} of {missed[2]} sampled locations.' if missed else 'You already show well in the searches checked; the aim is to keep it that way.') if R[t]['operating']['eligible'] else 'Confirm you are open before working on visibility.'}',
        'People check reviews before they call, and your listing has 1.': f'People check reviews before they choose, and your listing has {review_count:,}.',
        'Your public profile did not show a services list.': 'A clear list of what you offer helps them decide.',
        'Your Google listing and website show different contact details.': 'Customers need one reliable way to reach you.' if records['phone.website_match']['evidence_status'] != 'conflict' else 'Your listing and website show different numbers for this location.',
    }.items():
        assert old in tail, old
        tail = tail.replace(old, new)
    tail = once(tail, r'<div class="button-row">.*?</div>', '''<form class="cta-form" method="post" action="__REGISTER__">__CSRF__<button type="submit" class="btn btn-on-dark btn-register">Create my free account</button></form>
          <p class="share-link"><a href="mailto:?subject=''' + urllib.parse.quote(f'Business Growth Report {name}') + '''&amp;body=__SHARE__">Share by email</a></p>''')

    if not web.get('pages'):
        unread = 'Your website could not be read by the automated check, so no website comparison was made.' if info['website'] else 'No website was listed, so no website comparison was made.'
        for old, new in {'The first website comparison is in this report.': unread,
                         'Checks your hours and contact details, compares Google with your website': 'Checks your hours and contact details'}.items():
            tail = tail.replace(old, new)
    tail = order_tail(t, adapt_tail(t, tail))
    head = template[:template.index('<main id="main">')].replace('Observed 23 December 2026', f'Observed {observed}')
    page = template[template.index('</main>'):].replace('Observed 23 December 2026', f'Observed {observed}')
    head = re.sub(r'<title>.*?</title>', lambda m: f'<title>Business Growth Report — {e(name)}</title>', head, flags=re.S)
    head = re.sub(r'(<meta name="description" content=")[^"]*', lambda m: m.group(1) + e(f'Business Growth Report for {name}'), head)
    page = once(page, r'<footer>.*?</footer>', f'''<footer><div class="container"><p><strong>Greplio</strong> · Business Growth Report</p><p>Public listing observed {observed}; Google Maps positions sampled {ranked} from the first 20 results at {" or ".join(str(n) for n in sorted({len(s["points"]) for s in scans.values()}))} places per search. Prepared {day(R[t]['assessed_at'])}. Greplio does not guarantee rankings, customers or revenue.</p><p class="technical-audit-note"><a href="__TECHNICAL__">Detailed technical report</a></p></div></footer>''')

    # Script: same behavior, this business's measurements.
    # The frame is the widest, finest grid; every marker carries its own position.
    widest = max(scans.values(), key=lambda s: (s['radius_meters'], len(s['points'])))['points']
    lats = [next(p['lat'] for p in widest if p['row'] == i) for i in range(side(widest))]
    lngs = [next(p['lng'] for p in widest if p['column'] == i) for i in range(side(widest))]
    first_kw = json.dumps(found_first[0])
    page = once(page, r'const GRIDS = \[.*?\];\n', 'const GRIDS = ' + json.dumps(grids).replace('<', '\\u003c') + ';\n')
    page = once(page, r'const scan = GRIDS\.find\(\(entry\) => entry\.keyword === keyword\) \?\? GRIDS\[0\];', "const scan = GRIDS.find((entry) => entry.keyword === keyword) ?? GRIDS[0]; document.querySelector('.map-extent').textContent = `About ${scan.miles} miles from center to each edge`;")
    page = once(page, r'const LATITUDES_BY_ROW = \[.*?\];', f'const LATITUDES_BY_ROW = {json.dumps(lats)};')
    page = once(page, r'const LONGITUDES_BY_COLUMN = \[.*?\];', f'const LONGITUDES_BY_COLUMN = {json.dumps(lngs)};')
    page = once(page, r'const CENTER = \[.*?\];', f'const CENTER = [{(lats[0] + lats[-1]) / 2}, {(lngs[0] + lngs[-1]) / 2}];')
    page = once(page, r'const notes = \{.*?\n      \};', 'const sentence = (keyword, n) => `${keyword}: the listing appeared in ${n.top3 + n.top10 + n.top20} of ${n.top3 + n.top10 + n.top20 + n.none} sampled locations, with ${n.top3} in positions 1–3, ${n.top10} in positions 4–10, ${n.top20} in positions 11–20 and ${n.unavailable} unavailable measurements.`;')
    page = once(page, r"let currentKeyword = 'handyman plumber';", f'let currentKeyword = {first_kw};')
    page = once(page, r'mapSummary\.textContent = notes\[keyword\]\(counts\);', 'mapSummary.textContent = sentence(keyword, counts);')
    page = once(page, r"renderKeyword\('handyman plumber'\);", f'renderKeyword({first_kw});')
    page = once(page, r'preparedDescription\.textContent = `BUSINESS offers these services: [^\n]*', 'preparedDescription.textContent = describeOffer(' + json.dumps(name).replace('<', '\\u003c') + ', selected.map((service) => service.name), listText);')
    page = once(page, r"const openingDots = \{.*?(?=    const serviceInputs)", '')
    words = lambda text: text.replace('website-derived suggestion', 'suggestion').replace('Website-derived suggestion', 'Suggestion').replace('website suggestion', 'suggestion').replace('possible services on your website', 'possible services in your public information').replace(
        ' without substantiation in the evidence', '').replace('unverified superlative', 'superlative').replace('The unverified &#x27;', 'The &#x27;').replace(
        'Your website was slow to load in our test. Your website loads.', 'Your website was slow to load in our test.')
    return head + words(main) + words(adapt_terms(t, tail)) + words(adapt_terms(t, page))


GUARD = """<style>.service-chips *,#prepared-description,.preview-panel p{overflow-wrap:anywhere;min-width:0;max-width:100%}.service-columns,.service-columns>*{min-width:0}@media(max-width:700px){.demand-table td::before{display:block;margin-bottom:2px}.demand-table td{display:block;text-align:left}}
.strategy{font-size:1.05rem;max-width:60ch;margin-top:14px}
.score-card{display:flex;gap:18px;align-items:center;margin:16px 0;padding:18px}.score-card .ps-ring{width:104px;height:104px;flex:0 0 104px;border-radius:50%;display:grid;place-items:center;margin:0}.score-card .ps-ring span{font-size:1.7rem;font-weight:800}.score-card p{margin:0;text-align:left}.score-name{font-weight:700}.score-card .ps-status{font-weight:700}.score-note{font-size:.88rem;color:#4B5563}
.opp-head{display:flex;gap:8px 12px;justify-content:space-between;align-items:center;flex-wrap:wrap}.snapshot li .opp-head h3{margin:0;font-size:1.1rem}.snapshot li p{margin:6px 0 0}.opp-volume strong{font-size:1.5rem}.opp-bar{display:block;height:12px;border-radius:99px;background:#EDE9FE;overflow:hidden;margin-top:8px}.opp-bar i{display:block;height:100%;background:#15803D}.opp-next{font-size:.92rem;color:#374151}
.grow{margin:16px 0;padding:18px}.grow ul{list-style:none;margin:0;padding:0}.grow li{padding:12px 0;border-top:1px solid #E5E7EB}.grow h3{margin:0 0 4px;font-size:1.05rem}.grow li p{margin:4px 0 0}.grow .btn-register{background:#6D28D9;color:#fff}.cta-form{margin:18px 0 0}.btn-register{display:block;width:100%;min-height:60px;font-size:1.15rem;font-weight:800;cursor:pointer;border:0}.conversion .section-lede{color:var(--purple-100);margin-bottom:20px}.closing>p.share-link{max-width:none}.share-link{text-align:center;margin:12px 0 0;font-size:.85rem}.share-link a{color:#DDD6FE}.snapshot{padding:18px;margin:16px 0}.snapshot h2{margin:0 0 8px;font-size:1.2rem}.snapshot ul{list-style:none;margin:0;padding:0}.snapshot li{padding:14px 0;border-top:1px solid #E5E7EB;overflow-wrap:anywhere}
.other-results,.factor-block{margin-top:16px;padding:14px 18px}.other-results summary,.factor-block summary{cursor:pointer;font-weight:600}
#prepared-services-preview:empty{display:none}#product-picks label{min-height:40px;align-items:center}#product-picks .draft-text{margin:10px 0}.other-service-help.not-added{color:#B45309;font-weight:700}.for-you{border-left:3px solid #7C3AED;padding-left:10px}@media(max-width:420px){#coordinate-map{width:150%;max-width:none;margin-left:-25%;margin-top:34px}}
.copy-draft{border:1px solid #7C3AED;background:#fff;color:#6D28D9;border-radius:8px;padding:8px 14px;font-weight:600;cursor:pointer;min-height:40px}.copy-draft:disabled{border-color:#D1D5DB;color:#6B7280;cursor:not-allowed}#measurement-details>summary{padding-left:14px}.confirm-first label{display:flex;gap:8px;align-items:flex-start;overflow-wrap:anywhere}</style>
<script>
var serviceVerdicts={},servicePending={},serviceTimer;
function describeOffer(name,items,list){var extra=items.filter(function(x){return serviceVerdicts[x]==='amenity';}),work=items.filter(function(x){return extra.indexOf(x)<0;});
return (work.length?name+' offers these services: '+list(work)+'. ':'')+(extra.length?name+' '+(work.length?'also ':'')+'provides '+list(extra)+'. ':'')+'Get in touch to ask about your visit.';}
var SERVICE_MESSAGES={product:'Not added. That reads as a product. Enter a service you perform.',promotion:'Not added. That reads as an offer or discount. Enter the service itself.',pricing:'Not added. That reads as a price or payment condition. Enter the service itself.',slogan:'Not added. That reads as a slogan. Enter the service itself.',claim:'Not added. That reads as a claim about your business. Enter the service itself.',invalid:'Not added. I could not tell which service this is. Describe the work, such as “Gutter cleaning”.',unchecked:'Not added. I could not check this just now. Edit the entry to try again.'};
function checkService(v){if(location.protocol==='file:'){var h=document.querySelector('.other-service-help');if(h)h.textContent='Not added. Typed services can only be checked in the online report.';return;}
if(servicePending[v])return;servicePending[v]=true;var stop=new AbortController();setTimeout(function(){stop.abort();},20000);
var done=function(type){delete servicePending[v];serviceVerdicts[v]=type||'unchecked';var input=document.getElementById('other-service-name');if(input)input.dispatchEvent(new Event('input',{bubbles:true}));if(serviceVerdicts[v]==='unchecked')delete serviceVerdicts[v];};
fetch('__SERVICE_CHECK__',{method:'POST',signal:stop.signal,headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({entry:v})}).then(function(r){return r.ok?r.json():Promise.reject();}).then(function(d){done(d.type);},function(){done('unchecked');});}
function validServiceName(v){var help=document.querySelector('.other-service-help');if(!help)return '';if(!help.dataset.usual){help.dataset.usual=help.textContent+' What you type is sent to Greplio and checked by AI before it is added.';help.setAttribute('aria-live','polite');}
clearTimeout(serviceTimer);var type=serviceVerdicts[v];help.classList.toggle('not-added',!!type&&type!=='service'&&type!=='amenity');
if(!v){help.textContent=help.dataset.usual;return '';}
if(type==='service'){help.textContent='Added as your own entry. Only the wording was checked: add it only if you offer it.';return v;}
if(type==='amenity'){help.textContent='Added as an amenity you provide, not as a service. Keep it only if it is true today.';return v;}
if(type){help.textContent=SERVICE_MESSAGES[type]||SERVICE_MESSAGES.invalid;return '';}
help.textContent='Checking this entry…';serviceTimer=setTimeout(function(){checkService(v);},700);return '';}
document.addEventListener('click',function(event){var b=event.target.closest('.copy-draft');if(!b||b.disabled)return;var text=b.closest('article').querySelector('.draft-text').textContent.trim();
(navigator.clipboard?navigator.clipboard.writeText(text):Promise.reject()).then(function(){b.textContent='Copied';},function(){var r=document.createRange();r.selectNodeContents(b.closest('article').querySelector('.draft-text'));var s=getSelection();s.removeAllRanges();s.addRange(r);b.textContent='Text selected: copy it';});});
document.addEventListener('change',function(event){if(event.target.matches('.confirm-draft')){var c=event.target.closest('article').querySelector('.copy-draft');c.disabled=!event.target.checked;c.textContent='Copy text';}});
document.addEventListener('change',function(event){if(!event.target.closest('#service-options'))return;var ticked=[].map.call(document.querySelectorAll('#service-options input:checked'),function(i){return i.value;});
var changed=event.target.value;document.querySelectorAll('.confirm-draft[data-services]').forEach(function(box){if(JSON.parse(box.dataset.services).indexOf(changed)<0)return;box.checked=!box.hasAttribute('data-claims')&&JSON.parse(box.dataset.services).every(function(n){return ticked.indexOf(n)>-1;});var c=box.closest('article').querySelector('.copy-draft');c.disabled=!box.checked;c.textContent='Copy text';});});
document.addEventListener('change',function(event){if(!event.target.matches('.product-pick'))return;var box=event.target.closest('#product-picks');var list=[].map.call(box.querySelectorAll('.product-pick:checked'),function(i){return i.value;});
box.querySelector('.draft-text').textContent=list.length?'In our store you can find '+(list.length>1?list.slice(0,-1).join(', ')+' and '+list[list.length-1]:list[0])+'. Come and see us.':'Tick what you keep in stock.';var b=box.querySelector('.copy-draft');b.disabled=!list.length;b.textContent='Copy text';});
document.addEventListener('click',function(event){if(event.target.closest('a[href="#score-method"]'))document.getElementById('score-method').open=true;});
document.addEventListener('DOMContentLoaded',function(){var status=document.getElementById('prepared-description-status'),b=document.querySelector('[data-needs-services]');if(!status||!b)return;
var sync=function(){b.disabled=/^Not generated/.test(status.textContent.trim());b.textContent='Copy text';};new MutationObserver(sync).observe(status,{childList:true,subtree:true,characterData:true});sync();});</script>"""


def finish(page):
    """Counts match what was ticked, and no internal wording reaches the owner."""
    page = page.replace('15 July 2026', 'July 15, 2026')
    page = page.replace(' in this prototype', '').replace('Genuine 10×10 sample', '10×10 sample').replace('genuine 10×10 sample', '10×10 sample')
    page = page.replace('</head>', GUARD + '</head>', 1)
    for old, new in [("const otherName = otherServiceName?.value.trim() ?? '';", "const otherName = validServiceName(otherServiceName?.value.trim() ?? '');"), ('if (contribution <= 0) {', 'if (contribution < 0.01) {'), ('Math.ceil(rawJobs - 1e-10)', 'Math.max(1, Math.ceil(rawJobs - 1e-10))'), ('id="other-service-name"', 'id="other-service-name" maxlength="80"'), ('Public data · Observed ', 'Public data · Listing observed '),
                     ('add a name for the owner-provided service', 'your own entry is not added yet'), (": needsOtherName\n            ? 'Add a service name'", ": needsOtherName\n            ? 'Entry not added yet'"), ('Add a name for the owner-provided service to include it.', 'Your own entry appears here once it is added.'), ('<label for="job-revenue">', '<p class="table-note">The starting figures are examples, not yours. Replace them.</p><label for="job-revenue">')]:
        if old in page:
            page = page.replace(old, new)
    page = re.sub(r'\$\{selected\.length\} of \$\{websiteSuggestions\.length\}', '${websiteSelections.length} of ${websiteSuggestions.length}', page)
    for old, new in [('No unconfirmed website suggestion is included by default.', 'This version includes only the services you select.'),
                     ('No unconfirmed suggestion is included by default.', 'This version includes only the services you select.'),
                     (', awaiting approval', ''), ('The draft will use only services you select in this prototype.', 'The draft uses only the services you select.'), ('Contact details remain unapproved and are omitted until you confirm which address and phone number are current.', 'Contact details are left out of this draft.'), ('Prototype only; not saved or published.', 'Nothing is saved or published from this page.'),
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
        'On hold until you confirm you are open for business.')
    swaps['The request message is in this report. Reply drafts and complaint flags work after you connect. Recurring feedback analysis is planned. No review count or rating is promised.'] = (
        ('A request message, one reply draft and a review theme summary are in this report.' if reply else 'A request message and a review theme summary are in this report.') +
        ' Ongoing reply drafts after you connect are built but not yet proven on a live profile. No review count or rating is promised.' if eligible else
        'A review theme summary is in this report. No review requests are suggested until you confirm you are open for business.')
    if not eligible:
        swaps['Gives you a neutral message to ask every genuine customer, drafts a personal reply to each review and flags sensitive complaints. Spotting recurring feedback comes later.'] = 'Once your status is confirmed, can prepare a neutral request and reply drafts for your approval.'
        swaps['Build trust with more genuine reviews'] = 'Reviews, once your status is confirmed'
        swaps['Draft in this report'] = 'Prepared after you confirm your facts'
        swaps['Message in this report. Routine is yours to run'] = 'On hold until you confirm you are open for business'
        if not WEB.get(t, {}).get('pages'):
            swaps['Compared once in this report. Repeat checks planned'] = 'Needs a second public source, such as a website. Repeat checks planned'
    swaps['The service and description drafts are in this report. Category suggestions work after you connect. You confirm every fact before anything is published.'] = (
        'The service and description drafts are in this report. Category suggestions after you connect are built but not yet proven on a live profile. You confirm every fact before anything is published.'
        if eligible and any(r['key'] == 'services' and r['status'] != 'not_applicable' for r in R[t]['rows']) else 'Prepared after you confirm your facts. Nothing is published without your approval.')
    for old, new in swaps.items():
        if old in tail:
            tail = tail.replace(old, new)
        else:
            assert old.startswith(('Build trust', 'Gives you')) and old in tail, (t, old[:60])
    return tail


ORDER = {
    'discovery': ['find', 'Show customers', 'eviews', 'more reasons', 'reach', 'competitive', 'improving'],
    'trust': ['eviews', 'reach', 'more reasons', 'find', 'competitive', 'Show customers', 'improving'],
    'grow': ['competitive', 'eviews', 'more reasons', 'find', 'Show customers', 'reach', 'improving'],
    'status': ['reach', 'eviews', 'find', 'Show customers', 'more reasons', 'competitive', 'improving'],
}
ORDER['mixed'] = ORDER['discovery']


def for_you(t):
    """One measured fact per benefit; a benefit without one says nothing extra."""
    if not R[t]['operating']['eligible']:
        return {}
    ctx, ri, records = R[t]['context'], R[t]['review_intelligence'], {r['check']: r for r in R[t]['records']}
    lines = {}
    rows = sorted((r for r in DEMAND[t] if r['volume'] and r['total'] and r['group'] == 'customer'), key=lambda r: (r['top3'] * 2 >= r['total'], -r['volume']))
    if rows:
        r = lead_gap(t) or rows[0]
        lines['find'] = f'For “{r["keyword"]}” you are in the first three at {r["top3"]} of {r["total"]} places.'
    if ri['overdue']:
        lines['eviews'] = f'{ri["overdue"]} inspected review{"s" if ri["overdue"] > 1 else ""} older than a week {"have" if ri["overdue"] > 1 else "has"} no reply.'
    elif ctx.get('reviews') is not None and ctx.get('rating') is not None:
        lines['eviews'] = f'Your listing shows {ctx["reviews"]:,} review{"s" if ctx["reviews"] != 1 else ""} at {ctx["rating"]} stars.'
    if records.get('phone.click_to_call', {}).get('state') == 'PARTIAL':
        lines['reach'] = 'A call link on your website needs the correction shown above.'
    elif records.get('phone.website_match', {}).get('state') in ('PASS', 'CONFLICT'):
        lines['reach'] = 'Your listing and website phone numbers ' + ('match.' if records['phone.website_match']['state'] == 'PASS' else 'differ.')
    if (ctx.get('post_age_days') or 0) > 90:
        lines['more reasons'] = f'The newest post that public data returned is {ctx["post_age_days"]:,} days old.'
    # The same listings the comparison table shows.
    shown = sorted(c['reviews'] for c in [c for c in competitors(t) if (c['category'] or '') in DIRECT[t]][:5] if c['reviews'] is not None)
    if len(shown) > 1 and ctx.get('reviews') is not None:
        lines['competitive'] = f'The {len(shown)} comparable listings with a shown review count have {shown[0]:,} to {shown[-1]:,} reviews; yours has {ctx["reviews"]:,}.'
    named = website_services(t)[:3]
    if named:
        lines['Show customers'] = f'Your public information suggests {", ".join(named)}. Confirm which you offer.'
    return lines


OWNER_PART = {
    'find': 'Confirm the services you offer and the area you serve.',
    'Show customers': 'Tick what you currently offer or stock. Nothing unconfirmed is described.',
    'eviews': 'Read and approve each reply. Ask every genuine customer the same neutral way.',
    'more reasons': 'Supply your own real photos and approve each post before it is published.',
    'reach': 'Confirm your phone, hours and booking links, and ask whoever runs your website to make corrections.',
    'competitive': 'Decide which changes are worth acting on.',
    'improving': 'Read the summary and say what matters to you.',
}


def order_tail(t, tail):
    """Benefits in the order that matters to this business, and a closing offer that fits its goal."""
    strategy = R[t]['growth']['strategy']
    articles = re.findall(r'<article class="benefit">.*?</article>', tail, re.S)
    assert len(articles) == 7, (t, len(articles))
    title = lambda a: re.search(r'<h3>(.*?)</h3>', a).group(1)
    rank = lambda a: next(i for i, word in enumerate(ORDER[strategy['key']]) if word in title(a))
    start = tail.index(articles[0])
    end = tail.index(articles[-1]) + len(articles[-1])
    facts = for_you(t)
    tailored = lambda a: next((a.replace('</h3>', f'</h3><p class="for-you"><strong>For you now:</strong> {e(line)}</p>', 1) for word, line in facts.items() if word in title(a)), a)
    ranked_articles = [tailored(a) for a in sorted(articles, key=rank)]
    # Asking for a tick only makes sense where the report has boxes to tick.
    no_boxes = next(r for r in R[t]['rows'] if r['key'] == 'services')['status'] == 'not_applicable'
    owner_part = {**OWNER_PART, **({'Show customers': 'Check what you currently offer or stock. Nothing unconfirmed is described.'} if no_boxes else {})}
    owner = lambda a: next((a.replace('<p class="benefit-status">', f'<p><strong>You:</strong> {e(line)}</p><p class="benefit-status">', 1) for word, line in owner_part.items() if word in title(a)), a)
    tail = tail[:start] + '\n          '.join(map(owner, ranked_articles)) + tail[end:]
    goal = strategy['goal'][0].lower() + strategy['goal'][1:]
    if strategy['key'] == 'status':
        head, lede = 'First confirm you are open. Then grow.', 'Start with the status checklist above. There is no reason to pay for new customers until you have answered it.'
    else:
        head, lede = f'Let Greplio help you {goal}.', f'{strategy["plan"]} Focus on running your business while the groundwork is prepared for your approval.'
    if strategy['key'] != 'status':
        monthly = '<p class="section-lede">This report is one snapshot. Each month the work is to find new searches, check your services and products, watch competitors, support your reviews, improve your profile, watch for unexpected changes to it, put the most useful next step first and show what changed. Each item below says what is available now and what is planned.</p>'
        tail = tail.replace('<article class="benefit">', monthly + '<article class="benefit">', 1)
    for old, new in [('Let Greplio help you attract more customers.', head),
                     ('Focus on running your business. Greplio helps you improve how local customers find you, trust you and choose you.', lede)]:
        assert old in tail, (t, old)
        tail = tail.replace(old, e(new))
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
    return page


MOBILE = '<style id="v0232">.prepared-card{min-width:0}.prepared-card *{white-space:normal;min-width:0;overflow-wrap:anywhere}#review-themes{margin:20px 0;padding:18px;overflow-wrap:anywhere}@media(max-width:700px){.comparison-table .you-row{margin:0;padding:14px}}#review-themes h4{margin:12px 0 4px}@media(max-width:640px){.score-card{flex-direction:column;text-align:center}.score-card p{text-align:center}.prepared-grid{grid-template-columns:1fr}.business-identity-text{overflow-wrap:anywhere}}</style></head>'

def doc(title, content):
    return f'''<!doctype html><html lang="en-US"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>{e(title)}</title>
<style>body{{font:15px/1.55 system-ui,sans-serif;color:#111827;max-width:1100px;margin:0 auto;padding:20px;overflow-wrap:anywhere}}table{{width:100%;border-collapse:collapse;margin:12px 0 24px;table-layout:fixed}}th,td{{border:1px solid #E5E7EB;padding:8px;text-align:left;vertical-align:top}}th{{background:#F9FAFB}}img{{max-width:100%;border:1px solid #E5E7EB}}a{{color:#6D28D9}}@media(max-width:600px){{table,tbody,tr,td{{display:block;width:auto}}thead{{display:none}}td::before{{content:attr(data-label);display:block;font-weight:600;font-size:12px}}tr{{border:1px solid #D1D5DB;margin-bottom:10px}}}}</style></head>
<body><h1>{e(title)}</h1>{content}</body></html>'''


def table(head, lines):
    return '<table><thead><tr>' + ''.join(f'<th>{e(h)}</th>' for h in head) + '</tr></thead><tbody>' + ''.join(
        '<tr>' + ''.join(f'<td data-label="{e(h)}">{v}</td>' for h, v in zip(head, line)) + '</tr>' for line in lines) + '</tbody></table>'


ACCESS = {'PUBLIC_OBSERVABLE': 'Public', 'PUBLIC_PARTIALLY_OBSERVABLE': 'Public, narrower question', 'CONNECTED_REQUIRED': 'Needs connection', 'OWNER_CONFIRMATION_REQUIRED': 'Needs owner'}


def check_rows(t, area):
    return table(['Check', 'Result', 'What was seen', 'Public report'], [[e(r['label']), STATE[r['state']] if r['weight'] > 0 or r['state'] == 'NOT_APPLICABLE' else 'Diagnostic or not in public scope', e(clean(r['explanation'])), ACCESS[r['access']]] for r in R[t]['records'] if r['area'] == area])


def drafts(t, task, note):
    items = AI[t].get(task, {}).get('items') or []
    return f'<h3>{e(note)}</h3><p>Drafts for the owner to check. Nothing is sent or published.</p>' + table(['Draft', 'Detail', 'Owner must confirm'], [[e(clean(i['title'])), e(clean(i['text'])), 'Yes' if i['owner_confirmation'] else 'No'] for i in items]) if items else ''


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
    return f'<p>Showing the {min(5, len(items))} newest of {len(items)} posts returned.</p><p>{e(note)} This is a sample of the newest posts, not necessarily the full history. Public data does not report post type or publication status.</p>' + table(
        ['Date', 'Has a link', 'Text'], [[e(when(p.get('post_date') or p.get('timestamp') or '')), 'Yes' if p.get('links') else 'No', e((p.get('post_text') or p.get('snippet') or '')[:220])] for p in items[:5]])


def web_note(t):
    w = WEB.get(t, {})
    if not w.get('pages'):
        return '<p>No website could be opened for this business.</p>'
    return table(['Observation', 'Value'], [['Visited', e(day(w['collected_at']))], ['Response', w['status']], ['Secure connection', 'Yes' if w['https'] else 'No'], ['Fits a phone screen', 'Yes' if w['overflow'] <= 1 else 'No'],
                                            ['Load time, one test', f'{w["load_ms"] / 1000:.1f} s'], ['Pages opened', len(w['pages'])], ['Tap-to-call numbers', e(', '.join(sorted({fmt_phone(urllib.parse.unquote(x)) for x in w['tel_links']})) or 'None')],
                                            ['Booking or ordering links', len(w['booking_links'])], ['Social links', e(', '.join(domain(s['url']) for s in w['social']) or 'None')]])


# Assessment notes are kept, with their research wording turned into plain statements.
SCAFFOLD = [(r'\bwith no supplied\b', 'with no'), (r'\bin the supplied website\b', 'on your website'), (r'\bby the supplied website\b', 'by your website'), (r'\bevidence is supplied\b', 'was seen'), (r'\b(is|are) not supplied\b', 'were not seen'),
            (r'\s*\((?:[pr]\d+(?:,\s*)?)+\)', ''), (r'\bremains? UNKNOWN\b', 'could not be verified'), (r'\bUNKNOWN\b', 'not verified'), (r' or owner confirmation\b', ''),
            (r'\b1 public reviews\b', '1 public review'), (r'\b1 days\b', '1 day'),
            (r'\bwebsite evidence\b', 'website'), (r'\bseen website content\b', 'website content'),
            (r'but observed ranking terms also include handyman rates while the supplied pages show .*', 'and no rates or pricing content was seen on the pages opened.'),
            (r'The supplied feature list identifies[^.]*\. ', ''), (r'No service snippets were supplied\.', ''), (r'\bthe (supplied|provided) website evidence\b', 'your website'),
            (r'\b(supplied|provided) website (evidence|content|text)\b', 'website text'), (r'\bthe (supplied |provided )?evidence only shows page snippets and\b', 'page text was read, which'),
            (r'\bthe (supplied|provided) (search terms|search set)\b', 'the searches checked'), (r'\b(supplied|provided) (search terms|search set|priority searches)\b', 'searches checked'),
            (r'\bthe (supplied )?evidence shows\b', 'what we could see shows'), (r'\b(the )?(supplied|provided) (evidence|data|snippets?|content)\b', 'what we could see'),
            (r'\bthe evidence\b', 'what we could see'), (r'\b(supplied|provided) (pages|posts)\b', r'\2 read'), (r'\bare (supplied|provided)\b', 'were available'),
            (r'\bis (not )?evidenced\b', r'was \1seen'), (r'\bobserved ranking terms\b', 'searches checked'), (r'\bobserved (customer )?(search(es)?)( terms)?\b', 'searches checked'),
            (r'\btracked customer terms\b', 'customer search terms'), (r'\bis not asserted\b', 'was not tested'), (r'\s*\(?\b(features|listing|website|search)\.\w+\)?', ''),
            (r'\benquir', 'inquir'), (r'\bobserved\b', 'seen')]
# Instructions echoed back by the model are not findings.
SCAFFOLD.append((r'\bThe task says a website is not expected to contain [^;.]*; location/showroom content supports that intent without needing those words', 'Its location and showroom details support local searches'))
SCAFFOLD.append((r'\s*(A website is not expected to contain|The website does not need to contain)[^.]*near me[^.]*\.', ''))
SCAFFOLD.append((r'; [‘\'"]near[- ]me[’\'"] (is|intent is)[^.]*(?=\.)', ''))
SCAFFOLD.append((r'\bsupplied (?=(customer )?(search|searches|plumb\w*|page|website|evidence|listing|posts?|reviews?)\b)', ''))
SOURCE = {'listing': 'your listing', 'website': 'your website', 'reviews': 'your reviews', 'posts': 'your posts', 'search': 'searches checked'}


def source(r):
    kinds = dict.fromkeys(part.split('.')[0] for ref in (r.get('evidence_ref') if isinstance(r.get('evidence_ref'), list) else [r.get('evidence_ref') or '']) for part in str(ref).split(','))
    named = [SOURCE[k] for k in kinds if k in SOURCE]
    return ', '.join(named).capitalize() if named else 'Public listing data'


def details(t):
    notes = {'photos': '<p>Your listing photos were not analyzed, so nothing here judges them.</p>', 'posts': post_note(t), 'website': web_note(t)}
    body = f'<p><a href="__REPORT__">Back to your report</a></p><p>Every public check behind your report, the searches considered and where each observation came from.</p>'
    empty = re.compile(r'^(Assessed from the cited evidence\.?|No evidence was collected.*|(Partly )?(Not )?[Mm]et\.?)$')
    def said(r):
        text = clean(r['explanation'])
        for old, new in SCAFFOLD:
            text = re.sub(old, new, text, flags=re.I)
        text = re.sub(r'searches checked (phrases|intent)', r'search \1', text.strip())
        text = re.sub(r'(^|\. )([a-z])(?=[a-z])', lambda m: m[1] + m[2].upper(), text)
        return '—' if empty.match(text) or not text else text
    for i, area in enumerate(std['order'], 1):
        # A description that disagrees with the website is reported under the description.
        home = lambda r: 'description' if r['explanation'].startswith('Your listing description mentions') else r['area']
        rows = [{**r, 'label': 'Description agrees with your website'} if home(r) != r['area'] else r for r in R[t]['records'] if home(r) == area and (r['weight'] > 0 or r['state'] == 'NOT_APPLICABLE')]
        known = [r for r in rows if not (r['state'] == 'UNKNOWN' and said(r) == '—')]
        unknown = [r['label'] for r in rows if r not in known]
        body += f'<h2 id="{area}">{i}. {e(std["areas"][area]["title"])}</h2>{notes.get(area, "")}'
        if known:
            body += table(['Check', 'Result', 'What was seen', 'Read from'], [[e(r['label'].replace('to confirmed offerings', 'to your offerings').replace('confirmed offerings', 'offerings')), STATE[r['state']], e(said(r)), '—' if r['state'] == 'UNKNOWN' else e(source(r))] for r in known])
        if unknown:
            body += f'<p>Not verified from public data: {e("; ".join(unknown))}.</p>'
        if not rows:
            body += '<p>No scored public check; see the report row.</p>'
    searched = R[t]['context']['demand']
    named = {'customer': 'Shown: customer search', 'price': 'Shown: price research', 'confirm': 'Shown: needs your confirmation', 'research': 'Left out: research question', 'brand': 'Left out: brand name', 'excluded': 'Left out: not relevant'}
    body += '<h2 id="searches">All searches considered</h2>' + table(['Search', 'Monthly searches in ' + DEMAND_META[t]['city'], 'Use in your report', 'Map places found / top three'], [[
        e(x['keyword']), '—' if x['volume'] is None else f'{x["volume"]:,}', named[x['group']], '—' if x['total'] is None else f'{x["found"]} / {x["top3"]} of {x["total"]}'] for x in searched])
    body += f'<p>Demand: {e(DEMAND_META[t].get("source") or "Google Ads city estimates")} for {e(", ".join(filter(None, [DEMAND_META[t]["city"], DEMAND_META[t].get("region"), DEMAND_META[t].get("country")])))} (location code {e(str(DEMAND_META[t].get("location_code") or "not recorded"))}), language {e(DEMAND_META[t].get("language") or "en")}, collected {day(DEMAND_META[t]["collected_at"])}. Name as listed on Google: {e(reports[t].get("listed_name") or reports[t]["name"])}. Map positions: Google Maps results at {" or ".join(str(n) for n in sorted({len(s["points"]) for s in GRID[t].values()}))} places per search. The two are different measurements.</p>'
    title = f'Detailed technical report: {R[t]["context"]["name"]}'
    return doc(title, body)



def claims(page):
    body = re.sub(r'<(script|style|head)\b.*?</\1>', '', page, flags=re.S)
    parts = re.split(r'<(?:section|nav|div class="card ps-table-card")\b[^>]*?(?:id="([\w-]+)")?[^>]*>', body)
    sections = {}
    for i in range(1, len(parts), 2):
        key = parts[i] or f'block{i}'
        sections[key] = sections.get(key, '') + ' ' + html.unescape(re.sub(r'<[^>]+>', ' ', parts[i + 1]))
    web, rows, records = WEB[T], {r['key']: r for r in R[T]['rows']}, {r['check']: r for r in R[T]['records']}
    searches = R[T]['growth']['searches']
    return {'facts': {'replies_seen': R[T]['context']['replies']['seen'] > 0, 'tel_link_seen': bool(web.get('tel_links')), 'https': bool(web.get('https')),
                      'booking_seen': records.get('booking.action_available', {}).get('state') == 'PASS', 'products_unknown': rows['products']['status'] not in ('scored', 'not_applicable'),
                      'services_unknown': rows['services']['status'] not in ('scored', 'not_applicable'),
                      'weak_searches': sum(1 for x in searches if x['relevance']['commercial'] and x['top3'] * 2 < x['total']),
                      'relevant_searches': sum(1 for x in searches if x['relevance']['commercial']), 'eligible': R[T]['operating']['eligible']}, 'sections': sections}


page = finish(generic(T)).replace('</head>', MOBILE, 1)
def singular(text):
    """A count of one takes the singular, wherever the count was written."""
    for plural, single in (('new reviews', 'new review'), ('services to confirm', 'service to confirm'), ('possible services', 'possible service'),
                           ('suggestions are shown', 'suggestion is shown'), ('services\\b', 'service')):
        text = re.sub(rf'(?<![\d,.])\b1 {plural}', f'1 {single}', text)
    return text


page = singular(page)
json.dump({'html': page, 'evidence': singular(details(T)), 'claims': claims(page)}, sys.stdout)
