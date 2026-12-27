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

# Every row that was BLOCKED on 25 December, inspected again on 27 December.
BAL = 'Checked 27 December: provider balance -0.0058 USD. '
again = {rid: BAL + text for rid, text in {
    '4.4': 'Resume (--resume) now applies discovery to retained reports; not run, because demand cannot be bought.',
    '4.7': '33 selected searches in the nine reports still have no usable measurement.',
    '4.17': 'Every held measurement has 100 points; 33 selected searches have none, and the hotel has 4 failed points.',
    '5.5': 'Amplifier, effects, drum, used-instrument and repair searches need demand data.',
    '5.6': 'Hotel booking searches remain unmeasured; wording no longer points to a services list a hotel lacks.',
    '5.7': 'Specialty searches remain unmeasured.',
    '5.10': 'Report 673 is still in the failed state.',
    '8.1': 'Nine of ten exist.', '8.2': 'Resume is built and tested with stand-ins; not run against the provider.',
    '8.9': 'A first-time build needs demand and map data.', '11.1': 'A first-time build needs demand and map data.',
    '11.3': 'Nine complete for what was measured.', '11.4': 'Retained reports await demand data for new searches.',
    '11.5': 'No new demand can be bought.', '11.6': '33 searches and the tenth report outstanding.',
    '14.2': 'Nine live reports.', '14.3': 'Nine standalone reports.', '14.4': 'Nine businesses.', '14.5': 'Nine businesses.'}.items()}
again['9.4'] = again['9.5'] = 'Checked 27 December: report prompts are still drafts; no owner approval. A test shows an approved version would run.'
again['10.3'] = 'Checked 27 December: 105 exposed links are still live (6 of the earlier 111 expired); no authorization yet.'
rows = [(r[0], r[1], r[2], r[3], again.get(r[0], r[4]), r[5]) for r in rows]

# The closure brief of 27 December.
T = 'tests/Feature/GrowthReportTest.php'
def c(rid, what, where, how, result, status='PASS'):
    add('C' + rid, what, where, how, result, status)
c('2.1', 'Resume outstanding measurements', 'growth-report:generate --resume', 'balance check', 'Waits for balance.', 'BLOCKED')
c('2.2', 'Veterinary report', 'pipeline', 'report 673 state', 'Failed: nothing could be bought.', 'BLOCKED')
c('2.3', 'Validate 33 unmeasured searches', B + 'GrowthReportCollector.php', 'snapshots', '33 outstanding.', 'BLOCKED')
c('2.4', 'Complete partial grids', 'resume re-runs failed points', 'snapshots', 'Hotel 4 points outstanding.', 'BLOCKED')
c('2.5', 'Reuse valid measurements', 'collector resume', T, 'Priced searches and complete grids are skipped.')
c('2.6', 'Genuine 10×10, identity, scope', 'evidence.json', 'all held scans counted', 'Held scans have 100 points, one radius per business; tenth and 33 searches outstanding.', 'BLOCKED')
c('2.7', 'Improved selection runs for retained reports', 'collector resume', T, 'Implemented and tested; not yet run on a retained report.', 'BLOCKED')
c('2.8', 'No fabricated measurements', 'measuredOnly()', T + '; review', 'Pass.')
c('3.1', 'Handyman core searches', 'reports', 'snapshot', 'Naming and review priority kept; 3 searches unmeasured.', 'BLOCKED')
c('3.2', 'Plumber safeguard', A + 'GrowthPriorities.php', 'report 659', 'Retained.')
c('3.3', 'Dental treatment advice and claim confirmation', PY, 'report 629; ' + Q, 'Treatment steps added; insurance, availability and new-patient claims need a tick.')
c('3.4', 'Catering ahead of one slow page load', 'GrowthPriorities', 'report 660', 'Catering is first; no duplicate priority.')
c('3.5', 'Retail product searches', 'resume', '-', 'Needs demand data.', 'BLOCKED')
c('3.6', 'Hotel local and booking searches', PY, 'report 615', 'Services-list advice removed; booking searches unmeasured.', 'BLOCKED')
c('3.7', 'Auto repair specialties and website', 'distinctIntents()', 'report 670', 'No website in public data, stated as such; specialty searches unmeasured.', 'BLOCKED')
c('3.8', 'Bakery category', 'GrowthReportAssessor::namedCategoryListed', T + '; report 671', 'A valid category is not marked down; score 79 to 82.')
c('3.9', 'Florist delivery and occasions', PY, 'report 672', 'No unavailable Google field advised; delivery searches unmeasured.', 'BLOCKED')
c('3.10', 'Veterinary personalized report', 'pipeline', '673', 'Not built.', 'BLOCKED')
c('4.1', 'Hotel denominator', PY, 'report 615', 'Counted over 296 checked places.')
c('4.2', 'Competitors compared over the same places', PY, 'review', 'Same checked places for all rows.')
c('4.3', 'Missing, unavailable, unverified, not applicable, deficient', A, Q, 'Kept distinct.')
c('4.4', 'Unverifiable lists are to be checked, not called absent', PY + ' next_action()', 'reports; review', 'Wording changed.')
c('4.5', 'Strengths and completed work recognized', PY, 'review', 'Pass.')
c('4.6', 'Specific recommendations', PY, 'review', 'Field and treatment specific.')
c('4.7', 'Scoring methodology unchanged', 'config/profile_score.php', 'git diff; scoring-verification.json', 'No weight changed.')
c('4.8', 'Snapshot and assessment identifiers', 'snapshot.json records', 'snapshots', 'assessment_id and standard 1.7 on every record.')
c('4.9', 'Re-judgment not shown as business change', PY, 'reports', 'Reports show no trend; score movements are listed as reassessment.')
c('4.10', 'Consistency across report, evidence, drafts, benefits', 'ReportConsistency', 'build check; review', 'Nine builds passed.')
c('5.1', 'Proposed versions with evaluation evidence', 'ai-prompts.md', 'run records', 'Listed with weaknesses.')
c('5.2', 'Approval process completed', 'Admin AI Brain', 'database', 'Owner approval needed.', 'BLOCKED')
c('5.3', 'Activate only approved versions', 'Admin AI Brain', 'database', 'Nothing activated.', 'BLOCKED')
c('5.4', 'Runtime uses approved versions', 'activeFor()', T, 'Proven in test; no approved version to verify on DEV yet.', 'BLOCKED')
c('5.5', 'No AI detail in customer pages', PY, Q, 'Pass.')
c('6.1', 'Inventory and authority request', 'exposed-report-links.json', 'tracked files', '105 live links; request in the delivery.')
c('6.2', 'Revoke and verify', 'ProspectReportAccessService::revoke', '-', 'Waiting for authorization.', 'BLOCKED')
c('6.3', 'Replacement links', 'review routes', '-', 'Follows revocation.', 'BLOCKED')
c('6.4', 'No tokens in GitHub, application logs, public evidence', 'commit hook', 'log and archive search', 'No new link committed; application logs hold none. Web server access logs record visited addresses.')
c('6.5', 'Quota exhaustion', 'per-address daily cap', 'code; review', 'One address cannot use up the shared limit.')
c('6.6', 'Revocation during generation', 'GrowthReportBuilder::once', T, 'Files removed.')
c('6.7', 'Authorization, limits, isolation', 'access service', T + '; review', 'Pass.')
c('7.1', 'Registration and association', 'ClaimProspectReport', 'journey.json', 'Pass.')
c('7.2', 'Email verification', 'QueuedVerifyEmail', 'journey.json (DEV mail catcher)', 'Link verified the account.')
c('7.3', 'Existing and new accounts', 'redirect logic', 'journey.json', 'Pass.')
c('7.4', 'Social login', 'OauthLoginProvider', 'database', 'No provider is enabled on DEV.', 'NOT APPLICABLE')
c('7.5', 'Saved reports outlive the public link', 'isAvailableToOwner()', T, 'Kept for the owner until the data retention date (about 16 days after public expiry).')
c('7.6', 'Downloads and offline use', 'GrowthReportStore::page', Q, 'Pass on nine.')
c('7.7', 'Interactions and accessibility', 'template', Q, 'Pass on nine.')
c('8.1', 'Full regression', 'application', 'php artisan test', '1,272 passed, 0 failed (27 December).')
c('8.2', 'Browser and accessibility QA for ten', 'application', Q, '2,752 checks, 0 failed, on nine reports.', 'BLOCKED')
c('8.3', 'Reviews of the exact revision', 'reviews.md', 'three agent reviewers', 'No blockers. Agent reviews, not owner acceptance.')
c('8.4', 'Blockers fixed and re-reviewed', 'reviews.md', 're-review', 'Pass.')
c('8.5', 'Matrix updated', 'TRACEABILITY.md', 'generator', 'This file.')
c('8.6', 'Each previously blocked row inspected', 'this matrix', 'rows above', 'Dated evidence on each.')
c('8.7', 'No PASS on implementation claim alone', 'this matrix', 'tests, DEV checks, reviews', 'Unexecuted items left BLOCKED.')

# The activation brief and the commercial and geography brief (27 December, afternoon).
T = 'tests/Feature/GrowthReportTest.php'
def d(prefix, rid, what, where, how, result, status='PASS'):
    add(prefix + rid, what, where, how, result, status)
A_ = lambda *a: d('A', *a)
G_ = lambda *a: d('G', *a)
rows = [(r[0], r[1], r[2], r[3], r[4] + ' Superseded by rows A and G below.', r[5]) if r[0] in ('9.4', '9.5', '10.3', 'C5.2', 'C5.3', 'C5.4', 'C6.2', 'C6.3') else r for r in rows]
rows = [(r[0], r[1], r[2], r[3], r[4], 'PASS') if r[0] in ('9.4', '9.5', '10.3', 'C5.2', 'C5.3', 'C5.4', 'C6.2', 'C6.3') else r for r in rows]
REV = 'storage/app/private/security/revocation-verification.json'
A_('2.2', 'Inventory verified before execution', 'inventory', REV, '105, matching the authorized list.')
A_('2.3', 'Revoke links, keep reports and accounts', 'token rotation', REV, 'Report, user and claim counts and files unchanged.')
A_('2.4', 'Replacement benchmark links', 'report 668', REV, 'The one exposed benchmark link replaced; the other eight were not exposed.')
A_('2.5', 'Revoked links refused', 'DEV HTTPS', REV, '105 of 105 returned 404 (200 before).')
A_('2.6', 'Replacement works', 'DEV HTTPS', REV, '200.')
A_('2.7', 'Nothing unrelated modified', 'DEV database', REV, 'Other 567 reports identical; no production system touched.')
A_('2.8', 'No tokens in public files', 'commit hook', 'repository', 'No new link committed; old links in history are dead.')
A_('3.1', 'Approve and activate prompts', 'ai:report-prompts', 'ai-prompts.md', 'Passing versions activated; corrections 182, 183, 185 replace 181, 164, 174.')
A_('3.2', 'Versions and rollback kept', 'ReportPrompts', T, 'Tested.')
A_('3.3', 'Runtime provider, model, version verified', 'ai_executions', 'ai-prompts.md', 'deepseek-flash, the activated versions.')
A_('3.4', 'Evaluate on ten businesses', 'agent reviewer', 'ai-prompts.md', 'Nine have evidence; the veterinary clinic has none beyond its category.', 'BLOCKED')
A_('3.5', 'Keyword discovery 181', 'KeywordDiscovery', 'ten recorded runs', 'Corrected to 182.')
A_('3.6', 'Quality criteria', 'reviewer', 'ai-prompts.md', 'Judged, with notes.')
A_('3.7', 'Product prompt', 'ProfileAssessmentAi', 'ai-prompts.md', 'Never runs: no product data. Product assessment is incomplete.', 'BLOCKED')
A_('3.8', 'Success is not quality', 'review', 'ai-prompts.md', 'Four prompts failed despite successful calls.')
A_('3.9', 'Correct and re-evaluate failures', 'guards and rules', 'ai-prompts.md; ' + T, 'Done; headline left inactive and no longer run.')
A_('3.10', 'No production activation', 'DEV only', 'environment', 'Pass.')
A_('4.1', 'Measurements after balance restored', '--resume', 'balance -0.0058', 'Balance not restored.', 'BLOCKED')
A_('6.3', '90-day retention proposal', 'retention-proposal.md', 'document', 'Proposed, not implemented.')
G_('3', 'Category-based radius, configured and documented', 'config/growth_geography.php; GeographicScope', T, 'Applies to new measurements.')
G_('4', 'Geometry, separate wider area, kept baselines', 'GrowthReportCollector', T + '; review', 'Tested with stand-ins; not run against the provider.')
G_('4b', 'Plain coverage wording matching geometry', 'render.py coverage()', T + '; review', 'Miles, square grid.')
G_('5', 'Wider measurements compared for six businesses', 'geography.md', 'evidence', 'Only current-area counts exist; new areas not bought.', 'BLOCKED')
G_('6', 'How Greplio helps you grow, three benefits', 'render.py grow_block()', T + '; ' + Q, 'Nine reports.')
G_('7', 'Recurring value with true availability', 'template', 'review', 'Planned items labeled planned.')
G_('8', 'Strong businesses not made weak', 'grow_block()', 'review', 'Strengths stated; no score change for persuasion.')
G_('9', 'Early and final account buttons keep the report', 'render.py', T + '; ' + Q, 'Same form and token.')
G_('10', 'Comprehension test and owner interview script', 'agent reviewer; owner-interview-script.md', 'reviews.md', 'AI reviewer pass done, not customer feedback; script written.')
G_('10b', 'Test with five real owners', 'owners', '-', 'Not run.', 'BLOCKED')
G_('12', 'Specification and roadmap updated', 'standard; MASTER-ROADMAP', 'documents', 'Updated.')

# 27 December, after the owner-approved run ($1.7977): rows that depended on it, judged again.
RUN = 'approved run of 27 December; reconciliation and report pages in the evidence ZIP'
done = {
    '4.4': 'Ran on all ten reports.', '4.7': 'Up to eight searches measured per report; more would exceed the free-report limit.',
    '4.17': 'Superseded by the owner\'s adaptive decision: 3×3 screening, 5×5 where mixed, held 10×10 kept.',
    '5.5': 'Retail searches have demand data; the eight strongest are measured, others are shown as not measured.',
    '5.6': 'Booking and hotel searches measured.', '5.7': 'Specialty searches measured; home heating and cooling searches excluded.',
    '5.10': 'Veterinary report built.', '8.1': 'Ten of ten generated.', '8.2': 'Resume ran against the provider; held evidence was not bought again.',
    '11.1': 'Tenth report built from its request.', '11.3': 'Ten complete.', '11.4': 'Ran for ten.', '11.5': 'Collected for ten.', '11.6': 'Measured for ten.',
    '14.2': 'Ten live reports.', '14.3': 'Ten standalone reports.', '14.4': 'Ten businesses.', '14.5': 'Ten businesses.',
    'C2.1': 'Resumed and completed.', 'C2.2': 'Built.', 'C2.3': 'Measured or replaced by adaptive selection; unmeasured ones are labeled.',
    'C2.6': 'Superseded by adaptive grids; identity and area stated per report.', 'C2.7': 'Ran on the retained reports.',
    'C3.1': 'Measured; licensed trades wait for the owner.', 'C3.5': 'Demand collected.', 'C3.6': 'Measured.', 'C3.7': 'Specialties measured.',
    'C3.9': 'Delivery searches measured or awaiting the owner.', 'C3.10': 'Built.', 'C8.2': 'Ten reports; see qa.json.',
    'A3.4': 'Ten businesses have evidence.', 'A4.1': 'Measured in the approved run.', 'G5': 'Wider areas screened separately for each report.',
}
done['8.9'] = 'One report processed by the Horizon ai queue on held evidence, with spending paused.'
still = {
    'C2.4': 'The hotel\'s held 10×10 grid keeps 4 unavailable points; the report says 96 places were measured. Not bought again.',
}
for i, r in enumerate(rows):
    if r[0] in done:
        rows[i] = (r[0], r[1], r[2], RUN, done[r[0]], 'PASS')
    elif r[0] in still:
        rows[i] = (r[0], r[1], r[2], RUN, still[r[0]], 'BLOCKED')
missing = set(done) - {r[0] for r in rows}
assert not missing, missing

def cell(x): return str(x).replace('|', '\\|')
here = pathlib.Path(__file__).parent
count = {s: sum(1 for r in rows if r[5] == s) for s in ('PASS', 'FAIL', 'BLOCKED', 'NOT APPLICABLE')}
(here / 'TRACEABILITY.md').write_text('# Requirement traceability — completion and closure briefs\n\nDEV only. Not independent acceptance. ' + ', '.join(f'{v} {k}' for k, v in count.items() if v or k == 'FAIL') +
    '.\nProtected files named here (qa.json, journey.json, the link inventory and reader and prompt results) are in the evidence ZIP, not in this repository.\n\n| ID | Requirement | Implementation | Verification | Result | Status |\n|---|---|---|---|---|---|\n' +
    ''.join('| ' + ' | '.join(map(cell, r)) + ' |\n' for r in rows))
print(len(rows), count)
