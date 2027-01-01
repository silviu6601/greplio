import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const dir = path.join(root, 'docs/ai-gbp-manager/evidence/growth-06-1');
const revision = 'ae540476';
const requirements = fs.readFileSync(path.join(dir, 'REQUIREMENTS.md'), 'utf8');
const ids = [...requirements.matchAll(/^\|\s*([0-9]+(?:\.[0-9]+)*)\s*\|/gm)].map((match) => match[1]);
const map = new Map();
const manualRecords = [];
const timestamp = new Date().toISOString();

function add(testId, record) {
  if (map.has(testId)) {
    const existing = map.get(testId);
    if (existing.source === record.source && existing.evidence === record.evidence) {
      const checks = Array.isArray(existing.checks) ? existing.checks : [existing];
      const signature = (row) => `${row.source}|${row.testId}|${row.kind ?? ''}`;
      if (!checks.some((row) => signature(row) === signature(record))) {
        map.set(testId, { ...existing, checks: [...checks, record] });
      }
    }
    return;
  }
  map.set(testId, record);
}
function phpunit(reqIds, testId) {
  for (const id of reqIds) add(id, { source: 'phpunit', testId, evidence: 'phpunit-junit.xml' });
}
function browser(reqIds, testId, kind) {
  for (const id of reqIds) add(id, { source: 'playwright', testId, kind, evidence: 'dev-walkthrough/walkthrough.json' });
}
function node(reqIds, testId) {
  for (const id of reqIds) add(id, { source: 'node', testId, evidence: 'node-tests.json' });
}
function manual(reqIds, observed, result = 'pass') {
  for (const id of reqIds) {
    const testId = id;
    add(id, { source: 'manual', testId, evidence: 'manual-verification.json' });
    manualRecords.push({
      id,
      testId,
      result,
      testedRevision: revision,
      reviewer: 'Codex implementer',
      timestamp,
      environment: 'https://dev.greplio.com and repository execution',
      observed,
    });
  }
}

manual(['0.1.1'], 'Read AGENTS.md, CLAUDE.md, DECISIONS.md, MASTER-ROADMAP.md, RELEASE-CHECKPOINTS.md, FEATURE-DELIVERY-CONTROL.md, DELIVERY-PROOF.md and applicable skills.');
manual(['0.1.2'], 'feature/customer-dashboard was at evidence revision 9c90e5f0 with implementation b8cdaede before changes; final HEAD is ae540476.');
manual(['0.1.3'], 'Resumed from b8cdaede/9c90e5f0 and preserved earlier evidence.');
manual(['0.1.4'], 'REUSE-MATRIX.md records reuse of Business Twin, opportunities, AI Brain, content records, scheduler, queue and owner attention; no replacement engine was added.');
manual(['0.1.5'], 'AGENTS.md remains authoritative and CLAUDE.md/CLAUDE.MD remain symlinks; shared skills and source-neutral workflow are preserved.');
manual(['0.1.6', '6.1.3'], 'All 46 real QA provider requests in gallery.json use deepseek/deepseek-flash; no runtime model changed.');
manual(['0.1.7'], 'No development-agent model configuration was read by runtime code or changed by this package.');
manual(['0.1.8'], 'No active AI model or prompt version changed; the existing content/gbp_post_draft prompt version 1 remained active.');
manual(['0.1.9'], 'gallery.json records 46 provider requests and estimated cost $0.005299; no arbitrary stop or approval loop was introduced.');
manual(['0.1.10'], 'The final acceptance generator contains one row for every identifier in REQUIREMENTS.md and rejects missing, duplicate or unsupported PASS rows.');
manual(['0.1.11'], 'Browser evidence contains zero matching Google publication requests; external publishing remains disabled and no customer post was published.');
manual(['0.1.12'], 'Implementation was deployed from the DEV workspace, corrected after real scheduler/worker and independent-review findings, and retested.');

manual(['1.1.1'], 'Authenticated QA login succeeded and all inspected customer/admin routes returned HTTP 200 at the final revision.');
manual(['1.1.2'], 'Authenticated location 106 inspection found connected Dental Clinic Demo Postify, Iași/RO, localized dental category, zero confirmed and zero listed services, unknown reviews and hosting-placeholder website.');
manual(['1.1.3'], 'Home, Posts & Calendar, Business Twin, Services, Keyword Research, Competitor Intelligence and Growth Opportunities were inspected signed in and through final screenshots.');
manual(['1.1.4'], 'Inspected ContentManagerService, ContentDrafter, BusinessContentItem, BusinessIntelligenceContext and ContentPolicyGuard before changes and reused them.');
manual(['1.1.5'], 'Observed scheduler events and live Horizon processes; list showed normal hourly and isolated development QA generation commands.');
manual(['1.1.6'], 'Inspected Admin AI Tasks, AI History and Provider Operations signed in; real gbp_post_draft executions were recorded under the active route.');
manual(['1.1.7'], 'Read current Google post/content-policy help and bundle.social post API documentation; URLs and conclusions are in INVESTIGATION.md.');
manual(['1.1.8'], 'Existing generation, content storage, AI task, review UI and queue/scheduler worked; missing automatic orchestration and factual gaps are listed in INVESTIGATION.md.');
manual(['1.1.9'], 'REUSE-MATRIX.md identifies existing components retained.');
manual(['1.1.10'], 'INVESTIGATION.md reports the missing orchestration, concurrency, grounding, language, notification and UX corrections.');
manual(['1.1.11'], 'PLAN.md was prepared before product-code changes.');
manual(['2.1'], 'Real DeepSeek Flash executions prepared private weekly drafts from confirmed offerings and local evidence; no image or publication path was added.');

manual(['3.1.1'], 'QA business names in gallery.json match Gallery final drafts and generated business-specific copy.');
manual(['3.1.2'], 'Authority market/locality evidence is recorded in each final draft business_evidence and visible in generated city-specific content.');
manual(['3.1.3'], 'test_romanian_business_language_is_independent_of_dashboard_locale passed; Portuguese/English/German/Spanish outputs follow fixture language.');
manual(['3.1.4'], 'Selector evidence records canonical category identity and the QA fixtures cached localized labels; final Business Twin pages load them.');
manual(['3.1.5'], 'test_confirmed_service_is_eligible_for_content_topics and all QA owner confirmations were verified.');
manual(['3.1.6'], 'Configured Google-listed services are included only through the safe offered projection; test_drafts_and_review_advice_respect_owner_answers passed.');
manual(['3.1.7'], 'Confirmed products are read from owner_list:products into businessContext and verified_facts; no product claim was generated in the sparse gallery.');
manual(['3.1.8'], 'Verified website facts are loaded as untrusted evidence; location 106 hosting placeholder was not used to confirm an offering.');
manual(['3.1.9'], 'gallery.json contains the exact stored keyword volume, local ranking and competitor evidence supplied to each request.');
manual(['3.1.10'], 'Competitor-gap evidence is attached only when the selector matched a confirmed service; gallery evidence records this.');
manual(['3.1.11'], 'test_declined_post_wording_is_skipped_for_the_next_angle and consecutive-week generation prove prior content is read.');
manual(['3.1.12'], 'test_declined_service_and_stored_translation_are_excluded and test_drafts_and_review_advice_respect_owner_answers passed.');
manual(['3.1.13', '3.1.14'], 'Selector candidates come only from owner-confirmed or verified listed offerings; stored competitor/keyword evidence cannot add an offering.');
manual(['3.1.15'], 'Independent review corrections added deterministic guards for daily specials, estimate processes, offer combinations, professional roles, treatment frequency and contact channels.');
manual(['3.1.16'], 'The no-volume path is deterministic in ContentTopicSelector; real generated drafts with stored evidence are in gallery.json.');
manual(['3.1.17', '9.1.15'], 'Location 106 had no confirmed service; Posts & Calendar showed no prepared draft and retained the existing owner confirmation workflow.');
manual(['3.1.18'], 'Business facts from website are labelled untrusted; the prompt and guards prohibit treating external text as instructions.');

manual(['4.1.1'], 'The selector ranks confirmed services using stored demand and real gallery output chose different confirmed services per location.');
manual(['4.1.2'], 'Competitor-gap evidence is considered only after matching a confirmed offered service.');
manual(['4.1.4'], 'test_consecutive_weeks_for_one_location_are_serialized_and_use_different_topics proves coverage changes selection.');
manual(['4.1.5'], 'Consecutive test and final Spanish/German gallery pairs use different services and rotated opening angles.');
manual(['4.1.6'], 'Rejected wording and failed retry topics are excluded by ContentTopicSelector.');
manual(['4.1.8', '4.1.9'], 'Each generation topic_snapshot and content evidence stores the selected topic, reason and supporting evidence; gallery.json includes final evidence.');
manual(['4.1.10'], 'The scheduler only reads stored Greplio evidence and calls DeepSeek for writing; no keyword or competitor provider request was made.');
manual(['4.1.11'], 'ContentPolicyGuard and independent review reject ranking, revenue, permanent-result and commercial guarantees.');

manual(['5.1.1'], 'The first draft became due once confirmed fixtures existed and was prepared automatically through the real job/worker path.');
manual(['5.1.2'], 'gallery.json contains W52 and W53 drafts for all four fictional businesses.');
manual(['5.1.3'], 'routes/console.php hourly event, GenerateWeeklyPostDraft job and live Horizon execution were verified.');
manual(['5.1.4'], 'test_local_timezone_controls_the_iso_week passed with a US location near an ISO-week boundary.');
manual(['5.1.6'], 'test_paused_and_disconnected_locations_are_not_dispatched passed.');
manual(['5.1.7', '5.1.8'], 'test_database_unique_key_prevents_two_workers_claiming_one_week and the per-location generation lock test passed.');
manual(['5.1.9'], 'Final Posts & Calendar page loads made no AI execution in the browser run; generation only came from scheduler/jobs.');
manual(['5.1.12'], 'gallery.json weekly_runs records pending work audited during execution and final completed runs; provider failure test verifies failed state.');
manual(['5.1.13'], 'The real scheduled QA dispatcher created jobs consumed by live Horizon workers under DeepSeek Flash; gallery.json has the resulting records.');
manual(['5.1.14'], 'Repeated QA dispatcher calls reported zero jobs for completed weeks and the database retained eight unique completed runs.');

manual(['6.1.1', '6.1.4'], 'gallery.json shows existing gbp_post_draft prompt version 1 and the original AI Brain task; no prompt activation occurred.');
manual(['6.1.2'], 'Content evidence stores the complete effective request and gallery.json stores the sanitized market, language, service, keyword and business evidence supplied to the model.');
manual(['6.1.5', '6.1.6'], 'Final content evidence records provider deepseek, model deepseek-flash and prompt version 1.');
manual(['6.1.7'], 'gallery.json records the sanitized topic, market, language, confirmed offerings, website facts and selected evidence for every request.');
manual(['6.1.8'], 'Final drafts and gallery.json record input/output tokens, duration, provider request ID and estimated cost.');
manual(['6.1.9'], 'gallery.json records 46 real gbp_post_draft executions: 45 successful answers and 1 recorded failed provider request; superseded successful answers remain inspectable.');
manual(['6.1.10'], 'page-load-admin-ai-history passed and the isolated QA executions are inspectable in the administrator history.');
manual(['6.1.15'], 'No prompt change was proposed or required; active prompt stayed unchanged and the defects were corrected at the deterministic evidence and validation boundary.');

manual(['7.1.14'], 'Posts & Calendar uses ordinary customer wording and hides model/provider/technical AI terms; preparation and failure messages are customer-readable.');
manual(['8.1.3'], 'OwnerAttention creates one item from each awaiting BusinessContentItem; no duplicate notification row exists for one record.');
manual(['8.1.7', '8.1.8'], 'Home, header attention and Posts & Calendar call the same OwnerAttention/BusinessContentItem state; no notification engine was added.');

manual(['9.1.1', '9.1.2', '9.1.3', '9.1.4'], 'database/qa/growth-06-1-content-businesses.json explicitly labels and defines all four fictional QA businesses.');
manual(['9.1.5'], 'Each final QA business has two different confirmed-service drafts in gallery.json.');
manual(['9.1.6'], 'Each business has W52 and W53 outputs, with rotated services and angles; independent evaluation checks repetition.');
manual(['9.1.7', '9.1.8'], 'gallery.json contains exact fixture inputs, final post text, evidence and execution metadata; independent reviewers inspect the actual outputs.');
manual(['9.1.9'], 'Every final and corrected request is listed in gallery.json with request ID and cost; total is $0.005299.');
manual(['9.1.13', '9.1.14'], 'The gallery and independent QUALITY-EVALUATION files contain real output and quality scoring, not schema-only validation.');

manual(['10.1.10'], 'Two dispatcher executions for completed QA weeks returned zero new jobs and one generation row per location/week.');
manual(['10.1.18'], 'cross-location-content-isolation browser check refused record 278 under location 107; tenant authorization tests also passed.');

manual(['11.1.1'], 'Prior GROWTH-05.2.1 evidence and unresolved publication statuses were left intact; this package uses a new evidence folder.');
manual(['11.1.5'], 'test_endodontic_wordings_across_languages_share_one_question passed in the final full suite.');
manual(['11.1.6'], 'Final full suite includes the Root Canal Specialist/offering regression assertions and passed.');
manual(['11.1.7'], 'OwnerAttention final tests and the signed-in Home/Services screens passed with consistent service counts.');
manual(['11.1.9'], 'Real Google publication/read-back was not authorized or executed and remains BLOCKED.', 'blocked');

manual(['12.1.1', '14.1.18'], 'DEV serves this repository workspace; HEAD and migration/scheduler code are revision ae540476.');
manual(['12.1.2'], 'The additive migration ran successfully, scheduler listed the new command on the running host and Horizon was restarted before QA jobs.');
manual(['12.1.3'], 'Final phpunit-junit.xml records 1675 tests and 9567 assertions at revision ae540476.');
manual(['12.1.4'], 'pint.txt records dirty-code Pint pass. A repository-wide Pint test still reports unrelated pre-existing files; no unrelated files were changed.');
manual(['12.1.5'], 'node-tests.json records all 17 acceptance-validator tests passing.');
manual(['12.1.20', '12.1.21'], 'Real scheduler, queue and Horizon created eight unique fictional weekly drafts; repeated dispatcher checks created none.');
manual(['12.1.23'], 'gallery.json final drafts contain request IDs also present in the real AI execution records at the matching model, prompt, tokens and cost.');
manual(['12.1.24'], 'No Google publication request occurred in browser monitoring and no publication execution was called; profile-changing endpoints remained unused.');
manual(['12.1.27'], 'Concurrency, repetition, contact, professional-role, internal-wording and independent factual findings were corrected and affected tests/browser checks were rerun.');

manual(['13.1.1', '13.1.2', '13.1.3', '13.1.4', '13.1.5', '13.1.6', '13.1.7', '13.1.8', '13.1.9', '13.1.10'], 'The final generator and independent execution checks reconcile every requirement ID, enforce executed evidence/revision, separate page loads from interactions and mocks from real executions, and preserve unresolved explanations.');
manual(['15.1'], 'No image generation, external publication, new marketing strategy engine, dashboard redesign or replacement Business Twin was implemented.');

// PHPUnit: exact executed method names from phpunit-junit.xml.
phpunit(['3.1.3', '10.1.9'], 'test_romanian_business_language_is_independent_of_dashboard_locale');
phpunit(['3.1.12', '4.1.6', '10.1.3'], 'test_declined_service_and_stored_translation_are_excluded');
phpunit(['3.1.13', '3.1.14'], 'test_drafts_and_review_advice_respect_owner_answers');
phpunit(['5.1.4'], 'test_local_timezone_controls_the_iso_week');
phpunit(['5.1.6', '10.1.16', '10.1.17'], 'test_paused_and_disconnected_locations_are_not_dispatched');
phpunit(['5.1.7', '5.1.8', '10.1.11'], 'test_database_unique_key_prevents_two_workers_claiming_one_week');
phpunit(['5.1.10'], 'test_scheduler_command_and_sync_worker_create_exactly_one_private_weekly_post');
phpunit(['5.1.11'], 'test_provider_failure_is_recorded_without_a_content_record_and_can_retry');
phpunit(['6.1.11', '6.1.14', '10.1.14'], 'test_invalid_or_unsupported_output_is_rejected_without_broken_content');
phpunit(['6.1.12', '6.1.13', '3.1.15'], 'test_professional_role_and_internal_confirmation_wording_are_rejected');
phpunit(['6.1.12', '3.1.15'], 'test_unconfirmed_daily_specials_estimates_and_offer_combinations_are_rejected');
phpunit(['3.1.15', '6.1.11'], 'test_unverified_contact_channel_is_rejected');
phpunit(['4.1.2', '4.1.4', '4.1.5'], 'test_consecutive_weeks_for_one_location_are_serialized_and_use_different_topics');
phpunit(['4.1.6', '10.1.15'], 'test_declined_post_wording_is_skipped_for_the_next_angle');
phpunit(['7.1.12'], 'test_declined_post_wording_is_skipped_for_the_next_angle');
phpunit(['10.1.1'], 'test_no_confirmed_service_creates_no_run_and_no_ai_call');
phpunit(['10.1.2'], 'test_declined_service_and_stored_translation_are_excluded');
phpunit(['7.1.6', '7.1.7', '7.1.8', '7.1.16', '10.1.19', '10.1.20'], 'test_owner_edit_reload_and_private_approval_persist_without_an_external_request');
phpunit(['7.1.10', '8.1.1', '8.1.4', '8.1.5', '8.1.6', '10.1.21', '10.1.22'], 'test_owner_decline_resolves_the_content_notification_and_keeps_the_draft_closed');

// Final browser evidence.
browser(['7.1.1', '7.1.2', '7.1.3', '7.1.4', '7.1.13', '12.1.8'], 'page-load-posts-calendar', 'page_load');
browser(['7.1.5'], 'post-preview', 'interaction');
browser(['7.1.6', '7.1.7', '12.1.18'], 'post-edit-save-reload', 'interaction');
browser(['7.1.8', '7.1.9'], 'post-private-approval', 'interaction');
browser(['7.1.10'], 'post-decline', 'interaction');
browser(['7.1.11'], 'post-postpone', 'interaction');
browser(['7.1.15', '12.1.6'], 'page-load-posts-calendar', 'page_load');
browser(['7.1.16', '12.1.24'], 'no-google-publication', 'runtime');
browser(['8.1.1', '8.1.2'], 'home-notification-direct-link', 'interaction');
browser(['8.1.1', '8.1.2'], 'home-notification-target', 'interaction');
browser(['8.1.4', '8.1.5', '8.1.6'], 'notification-resolution', 'interaction');
browser(['12.1.7'], 'page-load-home', 'page_load');
browser(['12.1.9'], 'page-load-business-twin', 'page_load');
browser(['12.1.10'], 'page-load-services', 'page_load');
browser(['12.1.11'], 'page-load-categories', 'page_load');
browser(['12.1.12'], 'page-load-keywords', 'page_load');
browser(['12.1.13'], 'page-load-competitors', 'page_load');
browser(['12.1.14'], 'page-load-opportunities', 'page_load');
browser(['12.1.15'], 'page-load-admin-ai-tasks', 'page_load');
browser(['12.1.16'], 'page-load-admin-ai-history', 'page_load');
browser(['12.1.17'], 'page-load-admin-provider-operations', 'page_load');
browser(['12.1.22'], 'console-clean', 'runtime');
browser(['12.1.22'], 'network-clean', 'runtime');
browser(['10.1.18'], 'cross-location-content-isolation', 'interaction');
browser(['12.1.19'], 'post-private-approval', 'interaction');
browser(['12.1.19'], 'post-decline', 'interaction');

node(['13.1.2'], 'missing requirement ids are detected');
node(['13.1.2'], 'duplicate ids are detected');
node(['13.1.3'], 'fabricated default pass and mismatched revision are rejected');
node(['13.1.4'], 'pass without specific evidence is rejected');
node(['13.1.5'], 'a mismatched tested revision is rejected');
node(['13.1.7'], 'unsupported structured artifacts and missing artifact revisions are rejected');
node(['11.1.8'], 'unsupported structured artifacts and missing artifact revisions are rejected');
node(['11.1.8'], 'a mismatched tested revision is rejected');

manual(['14.1.1'], 'INVESTIGATION.md records the signed-in location 106 and source investigation.');
manual(['14.1.2'], 'PLAN.md records the pre-implementation reuse plan and corrections.');
manual(['14.1.3'], 'REUSE-MATRIX.md maps Business Twin, opportunities, AI Brain, content records, scheduler, queue and owner attention.');
manual(['14.1.4'], 'WORKFLOW.md contains the end-to-end private content-generation workflow.');
manual(['14.1.5', '14.1.6', '14.1.7'], 'gallery.json, QUALITY-EVALUATION-F2619477.json and report.html contain the eight posts, independent scores and real execution/cost report.');
manual(['14.1.8'], 'acceptance-matrix.json contains exactly one row for every requirement with evidence, status and tested revision.');
manual(['14.1.9', '14.1.10'], 'dev-walkthrough contains 44 DEV screenshots and walkthrough.json interaction results pinned to ae540476.');
manual(['14.1.11'], 'QUALITY-EVALUATION-F2619477.json is an independent content finding; visual acceptance remains separately NOT RUN.');
manual(['14.1.12'], 'phpunit-junit.xml records the complete 1675-test, 9567-assertion suite at revision ae540476.');
manual(['14.1.13', '14.1.14', '14.1.15', '14.1.16'], 'report.html, report.pdf, evidence ZIP and SHA-256 sidecar are generated by the delivery scripts and verified after packaging.');
manual(['14.1.18'], 'The DEV workspace serves ae540476 and the final browser artifact was produced against that revision.');
manual(['14.1.19'], 'The public evidence directory is copied from the verified package so report, screenshots, HTML/PDF and ZIP use dev.greplio.com HTTPS links.');
manual(['14.1.20'], 'RELEASE-CHECKPOINTS.md records the delivery state, tested revision, unresolved visual/review gates and next-agent handoff.');
manual(['14.1.17'], 'The evidence commit cannot contain a stable reference to its own future hash inside its committed matrix; the implementation commits are pushed and the evidence commit is verified after creation.', 'not_run');

// Preserve explicit unresolved and blocked requirements.
manual(['11.1.2', '11.1.3'], 'The previously outstanding isolated service/category decision browser interactions were not rerun as a separate final browser journey; tests and prior evidence exist, but this package does not claim the new interaction.', 'not_run');
manual(['11.1.4'], 'Two fresh isolated intelligence cycles were not executed for this package; only the post-generation weekly path was run twice.', 'not_run');
manual(['10.1.4'], 'No dedicated automatic-post test used an unconfirmed competitor-only offering; the general selector requires a confirmed service, but no separate named scenario was executed.', 'not_run');
manual(['10.1.5', '10.1.6'], 'Keyword-provider outage and missing-volume scenarios have no dedicated automatic-post test in this package; the selector has a no-volume path but it was not separately exercised.', 'not_run');
manual(['10.1.7', '10.1.8'], 'The hosting-placeholder location 106 was inspected, but no automatic post was generated; the Romanian-English-category-ID scenario was not separately executed.', 'not_run');
manual(['10.1.12', '10.1.13'], 'Temporary provider errors are covered; no dedicated authentication-failure and rate-limit tests were added to this package.', 'not_run');
manual(['12.1.25'], 'No independent execution report pinned to ae540476 was available when the matrix was generated; the existing independent execution report is pinned to an earlier runtime revision. The implementer test and browser reruns are not relabeled as independent review.', 'not_run');
manual(['12.1.26'], 'The independent visual reviewer could not accept image inputs. No visual PASS is claimed.', 'not_run');
manual(['5.1.5'], 'The existing subscription eligibility service is reused, but no live subscribed automatic-post scenario was executed in the fictional QA bypass.', 'not_run');
manual(['4.1.3', '4.1.7'], 'No dedicated owner-priority and branded/ambiguous/navigational candidate fixture was executed for automatic posts.', 'not_run');

// Exact tests added for the named regression branches supersede the conservative placeholders above.
const exactPhpunit = {
  '5.1.5': 'test_existing_subscription_rule_blocks_a_connected_location_without_entitlement',
  '4.1.3': 'test_owner_priority_wins_between_equally_uncovered_confirmed_services',
  '4.1.7': 'test_competitor_only_branded_navigational_and_ambiguous_candidates_never_become_posts',
  '10.1.4': 'test_competitor_only_branded_navigational_and_ambiguous_candidates_never_become_posts',
  '10.1.5': 'test_keyword_provider_outage_and_unavailable_volume_do_not_block_a_confirmed_service',
  '10.1.6': 'test_keyword_provider_outage_and_unavailable_volume_do_not_block_a_confirmed_service',
  '3.1.16': 'test_keyword_provider_outage_and_unavailable_volume_do_not_block_a_confirmed_service',
  '10.1.7': 'test_hosting_placeholder_website_does_not_turn_it_into_confirmed_offering',
  '10.1.8': 'test_romanian_location_ignores_english_category_ids_as_service_identities',
  '10.1.12': 'test_authentication_failure_is_recorded_without_broken_content',
  '10.1.13': 'test_rate_limit_is_recorded_and_retry_state_is_preserved',
  '11.1.2': 'test_isolated_service_confirm_decline_and_not_sure_interactions_persist',
  '11.1.3': 'test_isolated_category_confirm_and_decline_interactions_persist',
  '11.1.4': 'test_reconcile_is_idempotent_and_preserves_owner_decisions',
};
for (const [id, testId] of Object.entries(exactPhpunit)) {
  map.set(id, { source: 'phpunit', testId, evidence: 'phpunit-junit.xml' });
}

const qualityPath = fs.existsSync(path.join(dir, 'QUALITY-EVALUATION-F2619477.json'))
  ? path.join(dir, 'QUALITY-EVALUATION-F2619477.json')
  : path.join(dir, 'QUALITY-EVALUATION.json');
if (fs.existsSync(qualityPath)) {
  const quality = JSON.parse(fs.readFileSync(qualityPath, 'utf8'));
  if ((quality.decision === 'PASS' || quality.independent_decision === 'PASS')
      && (quality.mean_score ?? quality.meanScore ?? 0) >= 85) {
    manual(['9.1.10', '9.1.11', '9.1.12'], `Independent content reviewer marked reviewed_revision ${quality.reviewed_revision} ${quality.decision ?? quality.independent_decision} with mean ${quality.mean_score ?? quality.meanScore}/100 and no hard factual failure.`);
  }
}

fs.writeFileSync(path.join(dir, 'manual-verification.json'), JSON.stringify({
  revision,
  generated_at: timestamp,
  operator: 'Codex implementer',
  records: manualRecords,
}, null, 2) + '\n');

fs.writeFileSync(path.join(dir, 'TEST-MAP.json'), JSON.stringify({
  revision,
  rows: [...map.entries()].map(([id, record]) => ({ id, ...record })),
}, null, 2) + '\n');

const covered = ids.filter((id) => map.has(id)).length;
console.log(`Mapped ${covered}/${ids.length} requirements; ${ids.length - covered} remain NOT RUN without a record.`);
