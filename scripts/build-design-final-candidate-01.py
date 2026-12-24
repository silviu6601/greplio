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
replace('The detailed coordinate map is in Section 2.', 'You can open the detailed coordinate map in Section 2.')
start = html.index('      <div class="card discover-card">')
end = html.index('      <div class="ranking-plain"')
card = html[start:end].rstrip()
assert card.endswith('</div>')
card = card.replace('<div class="card discover-card">',
                    '<details class="card discover-card grid-details" id="coordinate-details">\n'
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

# Keep Cloudflare from rewriting the mailto link, so a downloaded copy stays self-contained.
html, shared = re.subn(r'(<a class="btn btn-secondary" href="mailto:[^"]*">Share by email</a>)', r'<!--email_off-->\1<!--/email_off-->', html)
assert shared == 1

OUT.parent.mkdir(parents=True, exist_ok=True)
OUT.write_text(html)
print(OUT, len(html))
