"""Writes TRACEABILITY.md: one row for every numbered requirement of the completion brief."""
import pathlib

B = 'app/Services/GrowthReport/'
A = 'app/Services/ProfileOptimization/Score/Assessment/'
PY = 'resources/growth-report/render.py'
T = 'tests/Feature/GrowthReportTest.php'
Q = 'scripts/qa-growth-report.mjs (qa.json)'
NINE = 'Nine reports; the tenth is blocked (provider balance below zero).'
rows = []
def add(rid, what, where, how, result, status='PASS'):
    rows.append((rid, what, where, how, result, status))

add('2', 'Genuine opportunities without exaggeration or guarantees', 'resources/growth-report/, ' + A, 'agent reviews, reports', 'Findings tied to evidence; no score lowered, no guarantee.')

for i, (what, result) in enumerate([
    ('Single-column layout', 'No overflow or clipping at four widths.'), ('Personalized full-width headline', 'Checked per report and width.'),
    ('Opportunities before the assessment', 'Opening order checked.'), ('Score prominent in the opening', 'Opening order checked.'),
    ('19 numbered areas, five columns', '19 rows, five filled cells.'), ('Semantic indicator colours', 'Design unchanged; reviewed by eye.'),
    ('Expanded 10×10 grids', '100 points per measured search.'), ('Competitor comparisons', 'Section present.'), ('Services and products intelligence', 'Questionnaire and product picks exercised.'),
    ('Reputation, contact, conversion', 'Sections present.'), ('Prepared work', 'Three or more drafts; copy checked.'), ('Questionnaires and calculator', 'Exercised, including invalid input.'),
    ('Seven benefits open', 'Seven open blocks.'), ('Full-width button and small share link', 'Geometry checked.'), ('Technical audit and standalone HTML', 'Both views and offline copy.'), ('No PDFs added', 'No PDF code changed.')], 1):
    add(f'3.{i}', what, 'resources/growth-report/', Q if i != 16 else 'git diff', result)

add('4.1', 'Existing DataForSEO for demand and ranking', B + 'GrowthReportCollector.php', 'retained evidence', 'Unchanged integration.')
add('4.2', 'AI Brain for semantic work', B + 'KeywordDiscovery.php; ' + A + 'ProfileAssessmentAi.php', 'ai-prompts.md', 'Runs recorded per prompt.')
add('4.3', 'Deterministic calculation, validation, dedup, scoring', B, T, 'Pass.')
add('4.4', 'Discovery from categories, services, amenities, website, competitors', B + 'KeywordDiscovery.php, Collector', 'prompt v2 and evidence keys', 'Implemented; new reports only. Demand for new wordings cannot be bought now.', 'BLOCKED')
add('4.5', 'Distinguish intent kinds', A + 'SearchDemand.php (needs)', 'evidence view; next steps', 'Emergency and booking steps differ; other kinds grouped by need.')
add('4.6', 'Relevance and commercial intent beside volume', B + 'GrowthReportCollector.php', T, 'Pass.')
add('4.7', 'Measurement capacity for distinct services', 'distinctIntents()', T, 'Selection passes; the newly selected searches are not yet measured.', 'BLOCKED')
add('4.8', 'No core search dropped without evidence', 'SearchDemand, unconfirmed()', T, 'Handyman and florist searches restored; discovered searches now await confirmation.')
add('4.9', 'Generic searches not read as brands', 'KeywordIntelligenceService::isOwnBrand', T, 'S & D plumbing searches are generic again.')
add('4.10', 'Specialist titles need the category', 'unconfirmed()', T, 'Pass.')
add('4.11', 'Synonyms grouped, intents kept apart', 'GrowthReportCollector::stems', T, 'Pass.')
add('4.12', 'Volumes never summed', PY, 'code inspection, review', 'No sum across searches.')
add('4.13', 'Demand provenance', 'Builder demand_meta; ' + PY, 'evidence view', 'Source, place, code, language, date shown.')
add('4.14', 'Demand for the intended place', 'DataForSeoClient::resolveAdsLocationCode (state)', 'provider location list', 'All nine stored codes match city and state.')
add('4.15', 'Five distinct states', PY, Q, 'Gap, strength, confirm first, not measured, measurement unavailable.')
add('4.16', 'Unmeasured never called absent', PY, Q, 'Pass.')
add('4.17', 'Genuine 10×10 for selected searches', B + 'GrowthReportCollector.php', 'snapshot', '33 selected searches across nine reports have no usable measurement.', 'BLOCKED')
add('4.18', 'Rankings from valid observations only', 'measured()', T, 'Pass.')
add('4.19', 'No substitution or zero for failures', 'measuredOnly()', T, 'Pass.')
add('4.20', 'No arbitrary cap stops validation; abuse limits stay', 'config/growth_report.php', 'code, ' + T, 'Only provider balance stops measurement.')
add('4.21', 'Recommendations tied to offering and evidence', PY + ' next_action()', 'rendered reports', 'Steps name what the profile and website already say.')
add('4.22', 'Opportunities even with a high score', A + 'GrowthPriorities.php', 'reports scoring 90+', 'Each has priorities and opportunities.')

add('5.1', 'Handyman: core search, priorities, friendly name', 'SearchDemand, GrowthPriorities, WebsiteIdentity::friendlyName', T + '; report', 'Fixed; one-review weakness now a top-three priority.')
add('5.2', 'Plumbing: brand error, open-status safeguard', 'isOwnBrand', T + '; report', 'Fixed; safeguard unchanged.')
add('5.3', 'Dental: specialists, treatment steps, contact', 'unconfirmed(), next_action()', T + '; report', 'Pass.')
add('5.4', 'Restaurant: consistent catering class', 'unconfirmed()', 'report', 'Catering wordings now judged alike.')
add('5.5', 'Retail: product and service discovery', 'discovery prompt v2', 'report', 'Call-link finding kept; new product wordings need demand and map data.', 'BLOCKED')
add('5.6', 'Hotel: booking searches, separate listings', 'separate_listing()', 'report', 'Rules in place; five selected searches still unmeasured.', 'BLOCKED')
add('5.7', 'Auto repair: specialties selected', 'distinctIntents()', T, 'Selection passes; specialty searches still unmeasured.', 'BLOCKED')
add('5.8', 'Bakery: shown number vs tap-to-call', PY, 'report', 'Shown-as-text stated; offerings get separate steps.')
add('5.9', 'Florist: occasions, delivery, contradiction', PY + ', unconfirmed(), GrowthPriorities', T + '; report', 'Unread website no longer described as compared; claims are a question.')
add('5.10', 'Veterinary report', 'pipeline', 'queued job', 'Retried three times and marked failed: listing could not be bought.', 'BLOCKED')

add('6.1', 'Three priorities by relevance and evidence', A + 'GrowthPriorities.php', 'reports', 'Reviewed per report.')
add('6.2', 'Description edits not ahead of material problems', 'GrowthPriorities', 'reports', 'Unverifiable claim check ranks low when the site is unread.')
add('6.3', 'Each priority links to its action', PY, Q, 'In-page links resolve.')
add('6.4', 'Observed, why, what we prepare, owner part', PY, Q, 'Five fields per action.')
add('6.5', 'Drafts specific to the business', PY, Q, 'Friendly name used.')
add('6.6', 'Unconfirmed items never confirmed', PY, Q, 'Drafts stay locked until ticked.')
add('6.7', 'Service, product, amenity, promotion classes', A + 'ServiceEntryCheck.php', 'verify-service-entries.php (70/70, unchanged prompt v4)', 'Pass.')
add('6.8', 'Legitimate amenities accepted', 'ServiceEntryCheck', Q, 'Free parking, breakfast accepted.')
add('6.9', 'Slogans and invalid entries rejected', 'ServiceEntryCheck', Q + '; prompt-injection-eval.json', 'Pass.')
add('6.10', 'Select, deselect, reselect, custom, previews', 'template.html', Q, 'Mouse, keyboard and touch.')
add('6.11', 'TV mounting deselection', 'template.html', Q, 'Not reproduced by mouse, keyboard or touch.')
add('6.12', 'Download works without AI or credentials', B + 'GrowthReportStore.php', Q + '; ' + T, 'Offline, no token.')

add('7.1', 'Methodology and 19 areas unchanged', 'config/profile_score.php', 'git diff', 'No weight changed.')
add('7.2', 'Weights not changed to persuade', 'config', 'git diff', 'None changed. Priority order changed for very few reviews.')
add('7.3', 'Score never a ranking or forecast', PY, 'reports, review', 'Stated in the report.')
add('7.4', 'Unknown, unavailable, not applicable, deficient', A, Q, 'Kept distinct.')
add('7.5', 'Strengths recognised', PY, 'reports', 'Existing strength cards.')
add('7.6', 'One snapshot for all sections', B + 'GrowthReportBuilder.php', T, 'Pass.')
add('7.7', 'Cross-section consistency', 'ReportConsistency', 'build fails on a violation', 'Nine builds passed.')
add('7.8', 'City demand not grid searchers', PY, 'reports', 'Stated under the figures.')
add('7.9', 'No outcome caused by profile changes claimed', PY + ', AI validator', 'review', 'Pass.')

add('8.1', 'Ten genuine generations', 'pipeline', 'application', NINE, 'BLOCKED')
add('8.2', 'Resume only outstanding provider work', 'evidence.json per step', T, 'Built; waits for balance.', 'BLOCKED')
add('8.3', 'Reuse retained measurements', 'GrowthReportStore::adopt, --reassess', T, 'Nine rebuilt with no provider call.')
add('8.4', 'Reused report path', 'GenerateGrowthReportJob::ensure, ProspectReportService', T, 'Pass.')
add('8.5', 'Bounded retries', 'GenerateGrowthReportJob', 'veterinary job on DEV', 'Three attempts, 2 and 15 minutes apart.')
add('8.6', 'No duplicate generation or charge', 'ShouldBeUnique, build lock', 'DEV queue run', 'Duplicate dispatch ignored; a second visitor waits for the build in progress.')
add('8.7', 'Generation and failure states', 'prospects/report.blade.php', T, 'Preparing and failed messages.')
add('8.8', 'Loading a report buys nothing', 'ProspectReportController::show', T, 'Read only.')
add('8.9', 'Genuine queue flow on DEV', 'Horizon ai queue', 'DEV run', 'Two reports rebuilt in 10 s; a first-time build needs provider balance.', 'BLOCKED')
add('8.10', 'Rollback and detailed reporting', 'GROWTH_REPORT_ENABLED; ?detailed=1', T, 'Kept.')

add('9.1', 'Inventory of AI tasks', 'ai-prompts.md', 'database', '24 task keys.')
add('9.2', 'Versioned prompts in Admin AI Brain', 'PromptRegistryService', 'database', 'All versioned.')
add('9.3', 'Evaluation evidence and proposed versions', 'ai-prompts.md, prompt-injection-eval.json', 'run records', 'Listed with rejected-row counts.')
add('9.4', 'Authorized approval', 'Admin AI Brain', 'database', 'Report prompts are drafts; owner approval needed.', 'BLOCKED')
add('9.5', 'Approved versions run once activated', 'activeFor() first', 'code', 'In place; nothing activated yet.', 'BLOCKED')
add('9.6', 'Model, version, evidence, outcome, validation recorded', 'AiExecution', 'database', 'Evidence ids added. Keyword classification keeps its existing records.')
add('9.7', 'No AI detail shown to customers', PY + ', validator', Q, 'Pass.')
add('9.8', 'Grounding, injection, structure', 'validator, strict schemas', 'prompt-injection-eval.json', 'No injected output.')

add('10.1', 'Investigate exposed links incl. 668', 'tracked files', 'exposed-report-links.json', '111 live, 668 included.')
add('10.2', 'Inventory without tokens', 'protected storage', 'inventory file', 'Report ids, files, lines, expiry.')
add('10.3', 'Authorized revocation', 'ProspectReportAccessService::revoke', '-', 'Waiting for owner authorization.', 'BLOCKED')
add('10.4', 'Protected review links', 'signed review routes', 'delivery', 'New links are expiring and not committed.')
add('10.5', 'Block committed tokens', '.githooks/pre-commit', 'tests/Unit/CommittedSecretsGuardTest.php', 'Pass.')
add('10.6', 'Authorization, expiry, revocation, download, retention', 'ProspectReportAccessService', T, 'Pass.')
add('10.7', 'Anonymous paid classification limited', 'throttle, per-report and overall daily caps', T + '; QA hit the cap', 'Pass.')
add('10.8', 'Website reader protections', 'collect-website-observations.mjs', 'website-reader.json', 'Private and file addresses refused; local server got no request.')
add('10.9', 'Security regression on final revision', 'tests above', 'full suite, reader run', 'Pass.')

new = 'A first-time build of a new report needs provider balance.'
add('11.1', 'Report creation request', 'PublicProspectAnalysis', 'earlier DEV runs', new, 'BLOCKED')
add('11.2', 'Real queue execution', 'Horizon', 'DEV run', 'Jobs ran and retried.')
for rid, what in [('11.3', 'Data collection'), ('11.4', 'Keyword discovery'), ('11.5', 'Demand collection'), ('11.6', 'Ranking measurements')]:
    add(rid, what, B, 'retained evidence', 'Nine complete for what was measured; tenth and unmeasured searches outstanding.', 'BLOCKED')
for rid, what, how in [('11.7', 'Rendering', Q), ('11.8', 'Technical evidence access', Q), ('11.9', 'Questionnaire', Q), ('11.10', 'Service and product classification', Q),
                       ('11.11', 'Draft synchronisation', Q), ('11.12', 'Break-even incl. invalid input', Q), ('11.13', 'Standalone and offline', Q),
                       ('11.14', 'Registration with a dedicated test account', 'journey.json (labeled example.com addresses)'), ('11.15', 'Registration completes', 'journey.json'), ('11.16', 'Report on the right account', 'journey.json'),
                       ('11.17', 'Signed-in access', 'journey.json'), ('11.18', 'Cross-account refused', 'journey.json; ' + T), ('11.19', 'Keyboard and accessibility', Q),
                       ('11.20', '1440, 768, 390, 320', Q), ('11.21', 'Headings, text, colours, labels', Q), ('11.22', 'No overflow or errors', Q), ('11.23', 'Full regression', 'php artisan test')]:
    add(rid, what, 'application', how, 'Pass on nine reports.' if how.startswith(Q) else 'Pass.')

add('12', 'Independent reviews of the final revision', 'reviews.md', 'agent reviewers', 'Three reviewers, two areas each; all blockers fixed and re-reviewed.', 'PASS')
add('13', 'This matrix', 'TRACEABILITY.md', 'generator', 'Every numbered requirement listed.')
for i, (what, status) in enumerate([('Review index', 'PASS'), ('Ten live reports', 'BLOCKED'), ('Ten standalone reports and archive', 'BLOCKED'), ('Screenshots for every business', 'BLOCKED'), ('Full-page screenshots', 'BLOCKED'),
        ('Keyword and demand evidence', 'PASS'), ('10×10 evidence', 'PASS'), ('Factual verification', 'PASS'), ('Journey evidence', 'PASS'), ('Registration and association evidence', 'PASS'), ('Scoring verification', 'PASS'),
        ('Prompt version evidence', 'PASS'), ('Regression results', 'PASS'), ('Browser and accessibility results', 'PASS'), ('Security verification', 'PASS'), ('Final-revision reviews', 'PASS'),
        ('This matrix', 'PASS'), ('Evidence ZIP and checksum', 'PASS'), ('Implementation commits', 'PASS'), ('Specification and roadmap', 'PASS')], 1):
    add(f'14.{i}', what, 'delivery', 'URL checked from DEV', 'Nine of ten.' if status == 'BLOCKED' else 'Delivered.', status)
add('15', 'No redesign, no production deployment', 'git, config', 'inspection', 'Design kept; DEV only.')

def cell(x): return str(x).replace('|', '\\|')
here = pathlib.Path(__file__).parent
count = {s: sum(1 for r in rows if r[5] == s) for s in ('PASS', 'FAIL', 'BLOCKED', 'NOT APPLICABLE')}
(here / 'TRACEABILITY.md').write_text('# Requirement traceability — completion brief\n\nDEV only. Not independent acceptance. ' + ', '.join(f'{v} {k}' for k, v in count.items() if v or k == 'FAIL') +
    '.\nProtected files named here (qa.json, journey.json, the link inventory and reader and prompt results) are in the evidence ZIP, not in this repository.\n\n| ID | Requirement | Implementation | Verification | Result | Status |\n|---|---|---|---|---|---|\n' +
    ''.join('| ' + ' | '.join(map(cell, r)) + ' |\n' for r in rows))
print(len(rows), count)
