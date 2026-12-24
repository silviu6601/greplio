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

# One conversion section: the Section 6 price panel moves into Section 7
panel = re.search(r'      <div class="price-panel">.*?\n      </div>\n\n', html, re.S).group(0)
replace(panel, '')
start = html.index('      <div class="section-head">\n        <p class="kicker">7 · Get started</p>')
end = html.index('    </div>\n  </section>\n</main>')
share = re.search(r'<a class="btn btn-secondary" href="(mailto:[^"]*)">Share by email</a>', html[start:end]).group(1)
conversion = f'''      <div class="conversion">
        <p class="kicker">7 · Get started</p>
        <h2 id="start-title">Start growing your business with Greplio.</h2>
        <p class="conversion-lede">Create a free account, then connect your Google profile when you’re ready. Greplio will use your personalized report to prepare improvements for your approval.</p>
        <div class="conversion-offer">
          <p class="conversion-kicker">The planned AI Manager</p>
          <p class="conversion-price"><strong>$99</strong> <span>/ month per location</span></p>
          <p class="conversion-value">One manager to help more customers find, choose and contact your business.</p>
          <ul>
            <li><span>Today, as drafts</span> Review replies, Google posts and photo prompts for you to approve.</li>
            <li><span>After you connect</span> Checks of your profile for unexpected changes.</li>
            <li><span>Planned</span> Repeat map checks and an updated competitor comparison.</li>
            <li><span>Planned</span> A plain monthly summary of work and measured progress.</li>
          </ul>
        </div>
        <div class="button-row">
          <a class="btn btn-on-dark" href="https://dev.greplio.com/register">Create my free account</a>
          <a class="btn btn-outline-on-dark" href="{share}">Share by email</a>
        </div>
        <p class="conversion-note">Start for free. The $99/month AI Manager plan is not available for purchase yet. Nothing is published without your approval.</p>
      </div>
'''
html = html[:start] + conversion + html[end:]
replace('  /* V2.2.1: single-column storytelling;', '''  .conversion { margin-top: 18px; padding: 44px 40px; border-radius: 24px; background: var(--purple-950); color: var(--surface); }
  .conversion .kicker, .conversion-kicker { color: var(--purple-200); }
  .conversion h2 { max-width: 720px; color: var(--surface); font-size: clamp(30px, 4.6vw, 46px); margin-bottom: 16px; }
  .conversion-lede { max-width: 680px; color: var(--purple-100); font-size: 17px; margin-bottom: 0; }
  .conversion-offer { margin: 30px 0; padding-top: 28px; border-top: 1px solid var(--purple-700); }
  .conversion-kicker { margin-bottom: 6px; font-size: 12.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; }
  .conversion-price { margin-bottom: 10px; color: var(--purple-100); font-size: 18px; font-weight: 700; }
  .conversion-price strong { color: var(--surface); font-size: clamp(56px, 9vw, 76px); line-height: 1; letter-spacing: -.04em; }
  .conversion-value { max-width: 640px; color: var(--surface); font-size: 21px; font-weight: 700; line-height: 1.35; margin-bottom: 20px; }
  .conversion ul { list-style: none; display: grid; gap: 12px; margin: 0; padding: 0; color: var(--purple-100); font-size: 15px; }
  .conversion li span { display: block; color: var(--purple-200); font-size: 11.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; }
  .conversion .btn { min-height: 56px; padding: 15px 28px; font-size: 16px; }
  .btn-on-dark { background: var(--surface); color: var(--purple-950); }
  .btn-on-dark:hover { background: var(--purple-100); }
  .btn-outline-on-dark { border-color: var(--purple-200); color: var(--surface); }
  .btn-outline-on-dark:hover { background: var(--purple-800); }
  .conversion :focus-visible { outline-color: var(--surface); }
  .conversion-note { margin: 18px 0 0; color: var(--purple-100); font-size: 13.5px; }
  @media (max-width: 639px) { .conversion { padding: 30px 20px; } }

  /* V2.2.1: single-column storytelling;''')

# Keep Cloudflare from rewriting the mailto link, so a downloaded copy stays self-contained.
html, shared = re.subn(r'(<a class="btn btn-outline-on-dark" href="mailto:[^"]*">Share by email</a>)', r'<!--email_off-->\1<!--/email_off-->', html)
assert shared == 1

OUT.parent.mkdir(parents=True, exist_ok=True)
OUT.write_text(html)
print(OUT, len(html))
