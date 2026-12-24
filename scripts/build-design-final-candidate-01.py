#!/usr/bin/env python3
"""FINAL-CANDIDATE-01 = V2.2.3 plus targeted edits. V2.2.3 is read, never written."""
import pathlib
import re

SRC = pathlib.Path('public/design-v2-2-3-vlad-growth-report/index.html')
OUT = pathlib.Path('public/design-final-candidate-01-vlad-growth-report/index.html')
NAME = 'FINAL-CANDIDATE-01'
html = SRC.read_text()


def replace(old, new, count=1):
    global html
    assert html.count(old) == count, (old, html.count(old))
    html = html.replace(old, new)


# Labels and share link
replace('| V2.2.3 (Section 2)</title>', f'| {NAME}</title>')
replace('Design V2.2.3', f'Design {NAME}', 2)
replace('design-v2-2-3-vlad-growth-report', 'design-final-candidate-01-vlad-growth-report')

# Expandable coordinate grid
start = html.index('      <div class="card discover-card">')
end = html.index('      <div class="ranking-plain"')
card = html[start:end].rstrip()
assert card.endswith('</div>')
card = card.replace('<div class="card discover-card">',
                    '<details class="card discover-card grid-details" id="coordinate-details" open>\n'
                    '        <summary>See the detailed 10×10 coordinate grid</summary>', 1)
html = html[:start] + card[:-len('</div>')] + '</details>\n\n' + html[end:]
replace('  /* V2.2.1: single-column storytelling;',
        '  .grid-details > summary { cursor: pointer; min-height: 44px; display: flex; align-items: center; gap: 10px; color: var(--purple-700); font-weight: 800; }\n'
        "  .grid-details > summary::before { content: '▸'; }\n"
        "  .grid-details[open] > summary::before { content: '▾'; }\n"
        '  .grid-details[open] > summary { margin-bottom: 12px; }\n'
        '  .factor-block { margin-top: 26px; }\n'
        '  @media (max-width: 899px) { .map-frame { padding-bottom: 40px; } }\n\n'
        '  /* V2.2.1: single-column storytelling;')
replace("      renderKeyword('handyman plumber');\n",
        "      renderKeyword('handyman plumber');\n"
        "      // Point labels are sized from the rendered width, which is zero while collapsed.\n"
        "      document.getElementById('coordinate-details').addEventListener('toggle', () => renderKeyword(currentKeyword));\n")


# Customer decision factors inside "Be chosen"
def factor(name, pct, saw, tone, status):
    return f'''            <tr>
              <td data-label="What customers weigh"><span class="business-cell"><strong>{name}</strong><span class="micro">{pct}% put it in their top three</span></span></td>
              <td data-label="What we saw for you">{saw}</td>
              <td data-label="Status"><span class="status-chip status-{tone}">{status}</span></td>
            </tr>
'''


rows = ''.join([
    factor('Clear, complete information (hours, address, phone)', 32, 'Your listing and website show different addresses and phone numbers. Hours were not compared.', 'attention', 'Needs your confirmation'),
    factor('The most or best reviews', 30, '1 public review. The five competitors above have 10 to 158.', 'attention', 'Biggest gap we measured'),
    factor('Clear pricing or a deal/offer', 29, 'This report did not check your published prices or offers.', 'neutral', 'Not checked'),
    factor('The closest, or able to come to the customer’s home', 27, 'Your service area is not known from the data in this report.', 'neutral', 'Not checked'),
    factor('The best star rating', 27, '5.0 stars, based on one public review.', 'positive', 'Working for you'),
    factor('The best photos', 18, 'Photos were not compared in this report.', 'neutral', 'Not assessed'),
])
block = f'''      <div class="factor-block">
        <h3>What customers weigh when choosing a local business</h3>
        <div class="card table-shell">
          <table class="data-table factor-table">
            <caption class="sr-only">Six customer decision factors compared with the evidence in this report.</caption>
            <thead><tr><th scope="col">What customers weigh</th><th scope="col">What we saw for you</th><th scope="col">Status</th></tr></thead>
            <tbody>
{rows}            </tbody>
          </table>
        </div>
        <p class="table-note">Six of the eleven factors reported in <a href="https://www.brightlocal.com/research/consumer-search-behavior-decisions/">BrightLocal, “What makes consumers choose your business?”</a> (15 July 2026), a panel of 1,227 US consumers who had searched for a local business in the previous three months. It describes consumers as a group, not your customers in particular.</p>
      </div>

      <div class="insight-grid">'''
replace('      <div class="insight-grid">', block)

# Contact verification: identify the second listing where the owner is asked about it
replace('I cannot tell from public data which are current, so I will not call either one wrong.',
        'I cannot tell from public data which are current, so I will not call either one wrong. Your website was last observed on 20 December.')
replace('      <div class="confirm-card">',
        '''      <div class="duplicate-note">
        <span class="status-chip status-attention">Second listing · ownership not confirmed</span>
        <h3 style="margin-top:12px;">Another Google listing uses your name and website</h3>
        <p><strong>254 W 98th St, New York, NY 10025</strong> · rated 5.0 with <strong>68 public reviews</strong>. It is a separate listing from the one measured in this report. I do not assume it is yours.</p>
      </div>

      <div class="confirm-card">''')

# Three actions: same numbers, order and titles as the opening list
services = re.search(r'        <article class="card growth-action" id="move-services">.*?</article>\n', html, re.S).group(0)
contact = re.search(r'        <article class="card growth-action" id="move-contact">.*?</article>\n', html, re.S).group(0)
html = html.replace(services, '@@SERVICES@@').replace(contact, '@@CONTACT@@')
number = '<span class="action-number" aria-hidden="true">{}</span>'
services = services.replace(number.format(1), number.format(2)).replace('<h3>Make your services discoverable</h3>', '<h3>Make your services easier to discover</h3>')
contact = contact.replace(number.format(2), number.format(1)).replace('<h3>Give customers one clear way to reach you</h3>', '<h3>Confirm the right Google profile</h3>')
html = html.replace('@@SERVICES@@', contact).replace('@@CONTACT@@', services)

replace('<h3>Build genuine review momentum</h3>', '<h3>Build trust with more genuine reviews</h3>')

# Draft description: only confirmed services, no unconfirmed claims
replace("`Vlad Can Fix Anything in NYC is a handyman service offering ${listText(selected.map((service) => service.name))} for apartments, homes, and properties. Contact Vlad for help with repairs, installations, and property upkeep.`",
        "`Vlad Can Fix Anything NYC offers these services: ${listText(selected.map((service) => service.name))}. Get in touch to ask about your job.`")

# Approved hero headline: both sentences in one H1
replace('<h1 id="growth-title">Customers near you often see other handymen first.</h1>\n        <p class="hero-supporting">Here are three changes to help more customers find and choose you.</p>',
        '<h1 id="growth-title">Customers near you often see other handymen first. Here are three changes to help more customers find and choose you.</h1>')

# Section 6: break-even calculator plus one collapsed measurement accordion
replace('<p class="kicker">6 · Your monthly Greplio management</p>\n        <h2 id="monthly-title">What Greplio does each month, and what still requires you.</h2>',
        '<p class="kicker">6 · What it could mean for you</p>\n        <h2 id="monthly-title">Check what $99 a month would need to bring in.</h2>')
a = html.index('      <p class="section-lede">Current audit work, draft-only preparation')
b = html.index('      <div class="card calculator" id="break-even">')
html = html[:a] + html[b:]
replace(' This is illustrative only, not a customer acquisition forecast or promise.</p>', '</p>')
a = html.index('      <div class="price-panel">') if '<div class="price-panel">' in html[:html.index('id="get-started"')] else None
if a:
    html = html.replace(re.search(r'      <div class="price-panel">.*?\n      </div>\n\n', html, re.S).group(0), '', 1)
a = html.index('      <div class="progress-grid">')
b = html.index('    </div>\n  </section>', a)
html = html[:a] + '''      <details class="card disclosure" id="measurement-details">
        <summary>How Greplio measures your progress</summary>
        <h3>What is measured</h3>
        <ul>
          <li><strong>Work completed:</strong> what was prepared, approved and published.</li>
          <li><strong>Profile and visibility:</strong> Google Maps checks repeated over the same searches and area (repeat checks are planned), rating, review count and owner-reply coverage.</li>
          <li><strong>Customer interactions:</strong> calls, website clicks and direction requests. Planned: Greplio does not collect these yet.</li>
        </ul>
        <h3>What I will not claim</h3>
        <ul>
          <li>Calls and clicks are interactions, not confirmed sales.</li>
          <li>I will not claim every change caused a result.</li>
          <li>I cannot promise rankings, calls or revenue.</li>
        </ul>
      </details>
''' + html[b:]

# Section 7: customer benefits, the full capability list, then one call to action
ICONS = {
    'search': '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m20 20-4.8-4.8"/>',
    'star': '<path d="m12 3.5 2.6 5.4 5.9.8-4.3 4.1 1.1 5.8L12 16.8l-5.3 2.8 1.1-5.8-4.3-4.1 5.9-.8z"/>',
    'bars': '<path d="M4 20V11h4v9M10 20V4h4v16M16 20v-6h4v6M3 20h18"/>',
    'list': '<path d="M9 6h11M9 12h11M9 18h11M4 6h.5M4 12h.5M4 18h.5"/>',
    'phone': '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a1.5 1.5 0 0 1-1.6 1.5A16 16 0 0 1 3.5 5.6 1.5 1.5 0 0 1 5 4z"/>',
    'photo': '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.5"/><path d="m21 16-5-5-8 8"/>',
    'chart': '<path d="M4 4v16h16M7 15l4-4 3 3 5-6"/>',
}
BENEFITS = [
    ('search', 'Help more customers find your business',
     'Nearby customers can only choose you if you show up. Your listing was found in 95 of 100 sampled locations for “handyman plumber”, but in 12 for “handyman services”.',
     'Identifies the local searches that matter, finds visibility gaps, looks for new commercially relevant keywords and measures where you appear on Google Maps.',
     'The first keyword research and map check are in this report. Recurring research and monitoring are planned.'),
    ('star', 'Build trust with more genuine reviews',
     'People check reviews before they call, and your listing has 1. Genuine reviews help them decide with more confidence.',
     'Gives you a neutral message to ask every genuine customer, drafts a personal reply to each review and flags sensitive complaints. Spotting recurring feedback comes later.',
     'The request message is in this report. Reply drafts and complaint flags work after you connect. Recurring feedback analysis is planned. No review count or rating is promised.'),
    ('bars', 'Stay competitive in your local area',
     'Customers compare you with other businesses nearby, and those businesses keep changing.',
     'Compares you with the competitors in your searches, watches for meaningful changes and turns them into practical steps for your business.',
     'The first competitor comparison is in this report. Recurring monitoring is planned.'),
    ('list', 'Show customers everything you offer',
     'A customer who cannot see that you do their job may call someone else. Your public profile did not show a services list.',
     'Finds services to confirm, prepares an accurate service list and a service-focused description, and suggests relevant categories.',
     'The service and description drafts are in this report. Category suggestions work after you connect. You confirm every fact before anything is published.'),
    ('phone', 'Make it easy for customers to reach you',
     'Wrong hours or an old phone number can stop a customer at the last step. Your Google listing and website show different contact details.',
     'Checks your hours and contact details, compares Google with your website and flags unexpected profile changes.',
     'The first website comparison is in this report. Ongoing profile checks need your connected Google profile. You confirm which listings are yours.'),
    ('photo', 'Give customers more reasons to choose you',
     'An empty or outdated profile gives a customer little to judge your work by.',
     'Prepares useful Google posts and asks for real photos, based on your actual services, customer questions and reviews.',
     'Post drafts and photo requests work after you connect. Recurring content planning from questions and reviews is planned.'),
    ('chart', 'Understand what is improving',
     'Without a simple summary, you cannot tell what was done or whether it is worth paying for.',
     'Summarizes completed work, profile changes, visibility, review growth and, where available, calls, website clicks and direction requests.',
     'Planned. Calls, clicks and directions are not collected yet, and they are not confirmed sales.'),
]
blocks = ''.join(f'''          <article class="benefit">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">{ICONS[icon]}</svg>
            <div>
              <h3>{title}</h3>
              <p>{problem}</p>
              <p><strong>Greplio:</strong> {does}</p>
              <p class="benefit-status"><strong>Availability:</strong> {status}</p>
            </div>
          </article>
''' for icon, title, problem, does, status in BENEFITS)
NOW, DRAFT, CONNECT, LATER = 'In this report', 'Draft in this report', 'After you connect', 'Planned'
ROWS = [
    ('Checks that your opening hours are shown and accurate', CONNECT, 'Hours shown correctly on your listing.'),
    ('Keeps your phone number consistent between Google and your website', 'Compared once in this report. Repeat checks planned', 'Google and your website show a number you confirmed.'),
    ('Keeps your services and description accurate', DRAFT, 'The description and services match what you confirm.'),
    ('Flags unexpected edits to your profile', CONNECT, 'Each detected change is shown to you.'),
    ('Repeats comparable ranking measurements', 'Measured once in this report. Repeats planned', 'The same search measured from the same points.'),
    ('Researches relevant keywords', 'Done once in this report. Ongoing research planned', 'New search terms listed with demand where available.'),
    ('Monitors competitors', 'Compared once in this report. Monitoring planned', 'A short note on what changed and what is worth doing.'),
    ('Guides you on authentic photos', CONNECT, 'New real photos added to your profile.'),
    ('Prepares Google posts', CONNECT, 'Posts you approved and published.'),
    ('Plans content from customer questions and reviews', LATER, 'A short content plan tied to your confirmed facts.'),
    ('Drafts personalized review replies', CONNECT, 'New reviews with your approved reply.'),
    ('Detects sensitive complaints and recurring themes', 'Complaint flags after you connect. Themes planned', 'Flagged reviews, and themes with the reviews behind them.'),
    ('Sets up a neutral review-request routine', 'Message in this report. Routine is yours to run', 'Recent genuine reviews, whatever each customer says.'),
    ('Sends monthly progress summaries', LATER, 'A summary you can read in minutes.'),
]
rows = ''.join(f'<tr><td data-label="What Greplio does">{a}</td><td data-label="Availability">{b}</td><td data-label="How you can see the value">{c}</td></tr>\n' for a, b, c in ROWS)
start = html.index('      <div class="section-head">\n        <p class="kicker">7 · Get started</p>')
end = html.index('    </div>\n  </section>\n</main>')
share = re.search(r'<a class="btn btn-secondary" href="(mailto:[^"]*)">Share by email</a>', html[start:end]).group(1)
conversion = f'''      <div class="conversion">
        <p class="kicker">7 · Get started</p>
        <h2 id="start-title">Let Greplio help you attract more customers.</h2>
        <p class="conversion-lede">Focus on running your business. Greplio helps you improve how local customers find you, trust you and choose you.</p>
        <div class="conversion-offer">
          <p class="conversion-kicker">The planned AI Manager</p>
          <p class="conversion-price"><strong>$99</strong> <span>/ month per location</span></p>
        </div>
        <div class="benefits">
{blocks}        </div>
        <details class="disclosure management" id="management-details">
          <summary>See everything Greplio manages for your business</summary>
          <p>“After you connect” features are built but not yet proven on a live connected profile. You approve every change, confirm facts and supply your own photos.</p>
          <div class="card table-shell">
            <table class="data-table management-table">
              <caption class="sr-only">The 14 management capabilities, their availability and how you can see the value.</caption>
              <thead><tr><th scope="col">What Greplio does</th><th scope="col">Availability</th><th scope="col">How you can see the value</th></tr></thead>
              <tbody>
{rows}              </tbody>
            </table>
          </div>
        </details>
        <div class="closing">
          <h3>Start growing your business with Greplio.</h3>
          <p>Create your free account and take the first steps identified in your personalized report.</p>
          <div class="button-row">
            <a class="btn btn-on-dark" href="https://dev.greplio.com/register">Create my free account</a>
            <a class="btn btn-outline-on-dark" href="{share}">Share by email</a>
          </div>
          <p class="conversion-note">The proposed $99 subscription is not available for purchase yet. Nothing is published without your approval.</p>
        </div>
      </div>
'''
html = html[:start] + conversion + html[end:]
replace('  /* V2.2.1: single-column storytelling;', '''  .conversion { margin-top: 18px; padding: 44px 40px; border-radius: 24px; background: var(--purple-950); color: var(--surface); }
  .conversion .kicker, .conversion-kicker { color: var(--purple-200); }
  .conversion h2 { max-width: 720px; color: var(--surface); font-size: clamp(30px, 4.6vw, 46px); margin-bottom: 16px; }
  .conversion-lede { max-width: 680px; color: var(--purple-100); font-size: 17px; margin-bottom: 0; }
  .conversion-offer { margin-top: 24px; }
  .conversion-kicker { margin-bottom: 6px; font-size: 12.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; }
  .conversion-price { margin-bottom: 0; color: var(--purple-100); font-size: 18px; font-weight: 700; }
  .conversion-price strong { color: var(--surface); font-size: clamp(56px, 9vw, 76px); line-height: 1; letter-spacing: -.04em; }
  .benefits { margin: 28px 0; }
  .benefit { display: grid; grid-template-columns: 32px minmax(0, 1fr); gap: 16px; padding: 24px 0; border-top: 1px solid var(--purple-700); }
  .benefit svg { width: 32px; height: 32px; color: var(--purple-200); }
  .benefit h3 { color: var(--surface); font-size: 21px; margin-bottom: 8px; }
  .benefit p { max-width: 720px; color: var(--purple-100); font-size: 15px; margin: 0 0 8px; }
  .benefit p strong { color: var(--surface); }
  .benefit .benefit-status { margin: 0; color: var(--purple-200); font-size: 13px; }
  .benefit .benefit-status strong { color: var(--purple-200); }
  .disclosure > summary { display: list-item; cursor: pointer; min-height: 44px; padding: 10px 0; font-weight: 800; font-size: 16px; color: var(--purple-700); }
  #measurement-details { margin-top: 14px; }
  #measurement-details h3 { margin: 14px 0 6px; font-size: 17px; }
  .management { padding: 14px 0; border-top: 1px solid var(--purple-700); border-bottom: 1px solid var(--purple-700); }
  .management > summary { color: var(--surface); }
  .management > p { color: var(--purple-100); font-size: 14px; }
  .management .table-shell { color: var(--ink); }
  .management-table td:first-child::before { display: block; margin-bottom: 4px; }
  .closing { margin-top: 32px; }
  .closing h3 { color: var(--surface); font-size: clamp(24px, 3.4vw, 32px); margin-bottom: 10px; }
  .closing > p { max-width: 640px; color: var(--purple-100); }
  .conversion .btn { min-height: 56px; padding: 15px 28px; font-size: 16px; }
  .btn-on-dark { background: var(--surface); color: var(--purple-950); }
  .btn-on-dark:hover { background: var(--purple-100); }
  .btn-outline-on-dark { border-color: var(--purple-200); color: var(--surface); }
  .btn-outline-on-dark:hover { background: var(--purple-800); }
  .conversion :focus-visible { outline-color: var(--surface); }
  .closing .conversion-note { margin: 18px 0 0; font-size: 13.5px; }
  @media (max-width: 639px) { .conversion { padding: 30px 20px; } .benefit { grid-template-columns: minmax(0, 1fr); gap: 10px; } }

  /* V2.2.1: single-column storytelling;''')

# Section 1 only: confirm the listing, explain the meaning, all three searches, one opportunity
hero_start = html.index('<section class="hero"')
hero_end = html.index('<section id="be-discovered"')
hero = html[hero_start:hero_end]
def in_hero(old, new):
    global hero
    assert hero.count(old) == 1, old
    hero = hero.replace(old, new)
note = re.search(r'      <div class="card discovery-note">.*?\n      </div>\n\n', hero, re.S).group(0)
in_hero(note, '')
in_hero('        <p class="kicker">1 · Personalized growth summary</p>', '''        <div class="listing-check" role="group" aria-labelledby="listing-check-title">
          <h2 id="listing-check-title">Which Google listing is yours?</h2>
          <ul>
            <li><strong>158 W 72nd St</strong><span>1 review · top three for “handyman plumber” at 16 of 100 sampled locations</span></li>
            <li><strong>254 W 98th St</strong><span>68 reviews · top three for “handyman plumber” at 81 of 100 sampled locations</span></li>
          </ul>
          <p>This report measures the 72nd Street listing. Is the 98th Street listing also yours? <a href="#move-contact">See the contact check</a></p>
        </div>
        <p class="kicker">1 · Personalized growth summary</p>''')
in_hero('<p class="lede">We checked how easily customers can find your 72nd Street Google listing when searching nearby.</p>',
        '<p class="lede">Based on your 72nd Street listing, other businesses often appear ahead of you on Google Maps. This gives them an opportunity to attract customers before those customers discover your services.</p>')
def explain(keyword, text):
    global hero
    start = hero.index(f'<h3>Someone searches “{keyword}”</h3>')
    end = hero.index('</article>', start)
    hero = hero[:end] + f'  <p class="visibility-meaning">{text}</p>\n          ' + hero[end:]
explain('handyman plumber', 'You appear in the top three at 16 of 100 locations. At the other 84, competing listings appear ahead of you in the measured results.')
explain('handyman services', 'You never appear in the top three. At 88 locations, you are not even in the first 20 results.')
rates = '''          <article class="visibility-card">
            <div class="visibility-head">
              <h3>Someone searches “handyman rates”</h3>
              <p><strong>Found in 0 of 100 locations.</strong> <span>None in the top three.</span></p>
            </div>
            <div class="segmented-bar" role="img" aria-label="handyman rates: 0 positions 1 to 3, 0 positions 4 to 10, 0 positions 11 to 20, 100 not found in the first 20, 0 unavailable">
              <span class="seg seg-none" style="width:100%"></span>
            </div>
            <div class="visibility-breakdown" aria-hidden="true">
              <span><strong>0</strong> positions 1–3</span>
              <span><strong>0</strong> positions 4–10</span>
              <span><strong>0</strong> positions 11–20</span>
              <span><strong>100</strong> not found</span>
            </div>
            <p class="visibility-meaning">Your listing does not appear in the first 20 results at any sampled location.</p>
          </article>
'''
in_hero('        </div>\n\n        <div class="legend"', rates + '        </div>\n\n        <div class="legend"')
in_hero('      <nav id="growth-priorities"', '''      <div class="opportunity-card">
        <h2>Your growth opportunity</h2>
        <p>Build on your existing plumbing visibility and help more customers discover the other services you genuinely offer.</p>
      </div>

      <nav id="growth-priorities"''')
html = html[:hero_start] + hero + html[hero_end:]
replace('  /* V2.2.1: single-column storytelling;', '''  .listing-check { margin: 12px 0 16px; padding: 12px 14px; border: 1px solid var(--signal-attention-border); border-radius: 14px; background: var(--signal-attention-bg); }
  .listing-check h2 { margin: 0 0 6px; font-size: 17px; line-height: 1.3; }
  .listing-check ul { list-style: none; margin: 0 0 6px; padding: 0; }
  .listing-check li { display: flex; flex-wrap: wrap; gap: 0 10px; padding: 3px 0; font-size: 13px; line-height: 1.4; }
  .listing-check li span { color: var(--ink-soft); }
  .listing-check p { margin: 0; font-size: 13px; line-height: 1.45; }
  .listing-check a { font-weight: 700; color: var(--purple-700); }
  .visibility-meaning { margin: 8px 0 0; color: var(--ink); font-size: 13.5px; }
  .opportunity-card { margin-top: 14px; padding: 14px 16px; border: 1px solid #a7dcb8; border-radius: 16px; background: #ecf8f0; color: #14532d; }
  .opportunity-card h2 { margin: 0 0 4px; color: #14532d; font-size: 19px; }
  .opportunity-card p { margin: 0; font-size: 15px; }
  @media (max-width: 639px) { .hero .business-identity { margin-bottom: 0; } .listing-check { padding: 10px 12px; } }

  /* V2.2.1: single-column storytelling;''')

# Keep Cloudflare from rewriting the mailto link, so a downloaded copy stays self-contained.
html, shared = re.subn(r'(<a class="btn btn-outline-on-dark" href="mailto:[^"]*">Share by email</a>)', r'<!--email_off-->\1<!--/email_off-->', html)
assert shared == 1

OUT.parent.mkdir(parents=True, exist_ok=True)
OUT.write_text(html)
print(OUT, len(html))
