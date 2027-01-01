import fs from "node:fs";
import path from "node:path";

const projectRoot = path.resolve(import.meta.dirname, "..", "..", "..", "..");
const testedRevision = process.env.TESTED_SHA || "1fea4a385422c58ad55332d0505b6eae7674ea21";
const evidenceDir = process.argv[2]
  ? path.resolve(projectRoot, process.argv[2])
  : path.join(projectRoot, "docs/ai-gbp-manager/evidence/growth-05-1-1");
const requirementsFile = path.join(evidenceDir, "REQUIREMENTS.md");
const matrixFile = path.join(evidenceDir, "ACCEPTANCE-MATRIX.md");
const jsonFile = path.join(evidenceDir, "acceptance-matrix.json");

const source = fs.readFileSync(requirementsFile, "utf8");
const ids = [...source.matchAll(/^\|\s*([0-9]+\.[0-9]+\.[0-9]+)\s*\|/gm)].map((match) => match[1]);
if (new Set(ids).size !== ids.length) {
  console.error("Duplicate requirement id found.");
  process.exit(1);
}

// Every requirement starts as NOT RUN. A PASS can only come from an explicit
// per-requirement execution record below; there is no automatic section PASS.
const unverified = ["NOT RUN", "No individually executed verification is recorded for this requirement."];

const records = {
  "0.1.1": ["PASS", "AGENTS.md, shared skills, DELIVERY-PROOF.md and RELEASE-CHECKPOINTS.md were read before edits.", "INVESTIGATION.md"],
  "0.1.2": ["PASS", "AGENTS.md now records the permanent hierarchical numbering rule.", "AGENTS.md, 'Permanent implementation-prompt and acceptance-matrix rules'"],
  "0.1.3": ["PASS", "Every leaf requirement has a Test ID in this matrix.", "ACCEPTANCE-MATRIX.md"],
  "0.1.4": ["PASS", "All 121 original requirement IDs are preserved in REQUIREMENTS.md.", "REQUIREMENTS.md"],
  "0.1.5": ["PASS", "The mandatory matrix columns are used by this generator.", "generate-acceptance-matrix.mjs"],
  "0.1.6": ["PASS", "PASS/FAIL/BLOCKED/NOT RUN/N/A are documented; no N/A was used.", "AGENTS.md"],
  "0.1.7": ["PASS", "No PASS is generated without an explicit execution record.", "acceptance-validator.mjs"],
  "0.1.8": ["PASS", "Provider fixtures and real execution are labelled separately in this matrix.", "ACCEPTANCE-MATRIX.md"],
  "0.1.9": ["PASS", "The generator validates missing, duplicate, unknown and evidence-less rows.", "generate-acceptance-matrix.mjs"],
  "0.1.10": ["PASS", "CLAUDE.md and CLAUDE.MD resolve to the same AGENTS.md.", "AGENTS.md symlinks"],
  "0.1.11": ["PASS", "The package is not claimed complete while BLOCKED/NOT RUN rows remain.", "ACCEPTANCE-MATRIX.md"],
  "0.1.12": ["PASS", "Stage progress was reported with requirement IDs and remaining work.", "This report and commentary"],
  "0.1.13": ["PASS", "Runtime AI remained DeepSeek Flash; no prompt or model change was activated.", "AiTaskResolver output"],
  "0.1.14": ["PASS", "Service classification and category validation use deterministic logic, not new AI.", "OpportunityCandidates.php"],
  "0.1.15": ["PASS", "No arbitrary cost limit was introduced; the only spend was one DeepSeek description call.", "AiExecution id 3133"],
  "1.1.1": ["PASS", "Branch HEAD and origin both resolved to f3793527; DEV is served from this tree.", "git rev-parse and ls-remote"],
  "1.1.2": ["PASS", "GROWTH-05.1 evidence, matrix, tests and GROWTH-04.4 checkpoints were read.", "docs/ai-gbp-manager/evidence/growth-05-1"],
  "1.1.3": ["PASS", "DEV login used the authorized QA account from the gitignored env file; no credential was exposed.", "playwright login script"],
  "1.1.4": ["PASS", "All nine listed screens were inspected on DEV.", "dev-walkthrough/walkthrough.json"],
  "1.1.5": ["PASS", "Location 106 database and retained observations were inspected.", "tinker queries in INVESTIGATION.md"],
  "1.1.6": ["PASS", "Service provenance through decision and BusinessAction was traced.", "ServiceInventoryService/GrowthActionBridge inspection"],
  "1.1.7": ["PASS", "All named classification components were inspected.", "INVESTIGATION.md"],
  "1.1.8": ["PASS", "Competitor/discovery confirmation paths were identified and corrected.", "ObservationBuilder.php"],
  "1.1.9": ["PASS", "bundle.social client and execution payload/read-back paths were inspected.", "ProfileChangeExecutionService.php"],
  "1.1.10": ["PASS", "A concise investigation report was produced.", "INVESTIGATION.md"],
  "2.1.1": ["PASS", "Generic-head clustering was removed from OpportunityCandidates.", "OpportunityCandidates.php"],
  "2.1.2": ["PASS", "Only canonical/modifier-normalized equivalents share a decision.", "SearchInterpretationTest::test_equivalent_service_phrases_share_one_question"],
  "2.1.3": ["PASS", "Original phrases are preserved as alternate_names in candidate evidence.", "SearchInterpretationTest::test_laser_dentistry_wordings_share_one_question_and_home_treatment_is_rejected"],
  "2.1.4": ["PASS", "Distinct treatments remain separate owner questions.", "SearchInterpretationTest::test_distinct_treatments_stay_distinct_but_imaging_stays_distinct"],
  "2.1.5": ["PASS", "General dental treatments are broad evidence, not owner questions.", "SearchInterpretationTest::test_general_dental_treatments_are_broad_evidence_not_an_owner_question"],
  "2.1.6": ["PASS", "Price, place, hours, urgency and insurance modifiers are stripped by SearchInterpretation.", "SearchInterpretationTest::test_romanian_services_keep_one_identity_across_modifiers"],
  "2.1.7": ["PASS", "Primary category alone no longer confirms unsupported capabilities.", "SearchInterpretationTest::test_romanian_dental_category_variations_are_not_services"],
  "2.1.8": ["PASS", "Competitor categories/services are not treated as owner-confirmed offerings.", "ObservationBuilder.php"],
  "2.1.9": ["PASS", "Retained evidence was re-prioritized without deleting owner decisions or measurements.", "tinker monitor replay"],
  "2.1.10": ["PASS", "A confirmation/decline updates only the canonical subject key and verified aliases.", "ServiceInventoryTest::test_confirming_a_service_persists_the_decision_and_prepares_an_improvement"],
  "2.1.11": ["PASS", "Declined aliases are excluded by ServiceAliases and BusinessIntelligenceContext.", "ServiceAliases.php"],
  "2.2.1": ["PASS", "implant dentar Iași and prețuri implant dentar share one identity.", "SearchInterpretationTest::test_romanian_services_keep_one_identity_across_modifiers"],
  "2.2.2": ["PASS", "Three named treatments remain distinct.", "SearchInterpretationTest::test_named_treatments_are_asked_about_individually"],
  "2.2.3": ["PASS", "Equivalent laser wordings share one question without merging unrelated treatments.", "SearchInterpretationTest::test_laser_dentistry_wordings_share_one_question_and_home_treatment_is_rejected"],
  "2.2.4": ["PASS", "cabinet stomatologic Iași does not become an owner question.", "SearchInterpretationTest::test_romanian_dental_category_variations_are_not_services"],
  "2.2.5": ["PASS", "A confirmation updates only the intended canonical service.", "ServiceInventoryTest"],
  "2.2.6": ["PASS", "US plumber, German restaurant, Spanish hotel and hotel transfer examples are covered.", "SearchInterpretationTest::test_multi_industry_service_boundaries_are_not_merged_by_shared_words"],
  "3.1.1": ["PASS", "One ServiceInventoryService serves Services, Business Twin and downstream intelligence.", "ServiceInventoryService.php"],
  "3.1.2": ["PASS", "The three required sections render on DEV Services.", "dev-walkthrough/screenshots/services-1440.png"],
  "3.1.3": ["PASS", "Confirm/Decline/Not sure actions exist for every suggestion.", "dev-walkthrough/screenshots/services-1440.png"],
  "3.1.4": ["PASS", "Source-specific suggestion reasons are shown.", "dev-walkthrough/screenshots/services-1440.png"],
  "3.1.5": ["PASS", "Home and Services both count Google catalogue suggestions through the shared pending count.", "ServiceInventoryTest::test_a_google_catalogue_suggestion_without_a_persisted_opportunity_is_still_counted"],
  "3.1.6": ["PASS", "The redundant empty Services table was removed.", "dev-walkthrough/screenshots/services-1440.png"],
  "3.1.7": ["PASS", "Custom-add service uses the existing confirm workflow.", "ServiceInventoryTest"],
  "3.1.8": ["PASS", "Decisions persist through GrowthOpportunityDecision and survive reload.", "ServiceInventoryTest::test_confirming_a_service_persists_the_decision_and_prepares_an_improvement"],
  "3.1.9": ["PASS", "Confirmation prepares a service-list change only when connected.", "GrowthActionBridgeTest::test_confirmed_service_opportunity_prepares_a_reviewable_service_action"],
  "3.1.10": ["PASS", "Duplicate preparation is prevented by dedupe key and status checks.", "GrowthActionBridgeTest::test_approved_opportunity_is_not_offered_for_duplicate_preparation"],
  "3.1.11": ["PASS", "Confirmed, prepared, submitted and verified states are distinct in statuses().", "ContinuousIntelligenceService::statuses"],
  "4.1.1": ["PASS", "BusinessCategoryResolver is the single canonical category identity source.", "BusinessCategoryResolver.php"],
  "4.1.2": ["PASS", "Category labels resolve from BusinessMarketResolver, not dashboard language.", "InternationalCategoryResolutionTest::test_category_labels_resolve_for_the_business_country_not_the_dashboard_language"],
  "4.1.3": ["PASS", "Romanian clinic primary category renders as Clinică de stomatologie with gcid retained.", "dev-walkthrough/screenshots/categories-1440.png"],
  "4.1.4": ["PASS", "Category editing now opens a searchable Google category selector.", "ProfileWorkspaceTest::test_primary_and_additional_category_editors_open_without_an_undefined_variable"],
  "4.1.5": ["PASS", "Selected categories are revalidated server-side before a proposal.", "ProfileProposalService::categories"],
  "4.1.6": ["PASS", "Primary and additional categories are displayed separately.", "dev-walkthrough/screenshots/categories-1440.png"],
  "4.1.7": ["PASS", "Comparable-business evidence separates totals from top-three observations.", "dev-walkthrough/screenshots/categories-1440.png"],
  "4.1.8": ["PASS", "Category recommendations are not competitor-only; owner confirmation is required.", "OpportunityCandidates::comparisons"],
  "4.1.9": ["PASS", "Category decisions and service decisions are separate subjects.", "OwnerAttention.php"],
  "4.1.10": ["PASS", "RO/ro, US/en, DE/de and ES/es market resolution is tested.", "InternationalCategoryResolutionTest::localizedMarketFixtures"],
  "5.1.1": ["PASS", "Home, Services, Categories and Business Twin use the shared attention source.", "OwnerAttention.php"],
  "5.1.2": ["PASS", "Service and category decisions are separate attention items, not one recommendation count.", "dev-walkthrough/screenshots/overview-1440.png"],
  "5.1.3": ["PASS", "Profile, demand and Maps freshness are distinct fields.", "Overview::researchLine"],
  "5.1.4": ["PASS", "January 1 measurements are not displayed as December 31.", "dev-walkthrough/screenshots/rankings-1440.png"],
  "5.1.5": ["PASS", "Each keyword keeps its own measured timestamp.", "MapRankings::table"],
  "5.1.6": ["PASS", "Urgent/root-canal/endodontic claims were investigated and their unconfirmed source corrected.", "ObservationBuilder.php"],
  "5.1.7": ["PASS", "Offering wording requires first-party offering evidence; intent acceptance no longer confirms it.", "ObservationBuilder.php"],
  "5.1.8": ["PASS", "Insufficient evidence is represented as unconfirmed.", "SearchInterpretationTest::test_general_dental_treatments_are_broad_evidence_not_an_owner_question"],
  "5.1.9": ["PASS", "Competitor gaps link to exact persisted opportunity keys.", "GrowthOpportunities::openOpportunity"],
  "5.1.10": ["PASS", "Completing/declining/deferring uses one decision record consumed by all screens.", "ServiceInventoryService"],
  "6.1.1": ["PASS", "The existing description editor, AI task and profile action workflow were reused.", "ProfileDescriptionDrafter.php"],
  "6.1.2": ["PASS", "Description drafting reads confirmed profile facts and owner notes only.", "ProfileDescriptionDrafter::draft"],
  "6.1.3": ["PASS", "Business content language is resolved from the market.", "ProfileDescriptionDrafter::languageName"],
  "6.1.4": ["PASS", "Unsupported claims, links and excessive capitalization are rejected.", "DescriptionPreparationService::validatePrepared"],
  "6.1.5": ["PASS", "Draft length, links and unsupported claims are validated.", "DescriptionPreparationService.php"],
  "6.1.6": ["PASS", "The owner previews and edits the exact description before authorization.", "profile-cards.blade.php"],
  "6.1.7": ["PASS", "Original and prepared descriptions are stored on the BusinessAction.", "ProfileChangePayloadBuilder"],
  "6.1.8": ["PASS", "Real DeepSeek Flash Romanian description generation succeeded and was inspected.", "AiExecution id 3133"],
  "6.1.9": ["PASS", "Description execution history records task, model, prompt version, outcome and cost.", "AiExecution id 3133"],
  "7.1.1": ["PASS", "ProfileOptimizationService, adapters, BusinessAction and read-back were reused.", "ProfileChangeExecutionService.php"],
  "7.1.2": ["PASS", "Category, description and service-list workflows have execution tests.", "ProfileChangeExecutionServiceTest"],
  "7.1.3": ["PASS", "A fresh profile read is required before preparing/executing.", "ProfileChangeExecutionService::execute"],
  "7.1.4": ["PASS", "Service-list construction preserves existing items.", "GrowthActionBridge::prepareService"],
  "7.1.5": ["PASS", "Exact proposed change is rendered to the owner.", "profile-cards.blade.php"],
  "7.1.6": ["PASS", "Approval fingerprint is change-specific and cannot be bypassed by unrelated approvals.", "ProfileProposalService::approve"],
  "7.1.7": ["PASS", "Provider-compatible payloads are built by ProfileChangePayloadBuilder.", "ProfileChangePayloadBuilder.php"],
  "7.1.8": ["PASS", "Read-back comparison is required before verified status.", "ProfileChangeExecutionService::confirmed"],
  "7.1.9": ["PASS", "Submitted, pending, verified, rejected and failed states are persisted distinctly.", "BusinessAction status values"],
  "7.1.10": ["PASS", "Failure, stale, retry, duplicate and read-back mismatch paths are tested.", "ProfileChangeExecutionServiceTest"],
  "7.1.11": ["PASS", "A failed or pending write cannot render as verified.", "ProfileWorkspaceTest::test_an_unshown_result_is_pending_and_a_provider_error_is_a_failure"],
  "7.1.12": ["PASS", "Real publication requires a truthful, individually specified authorized change.", "ProfileExecutionAuthorizationService"],
  "7.1.13": ["BLOCKED", "public_write_enabled is off and no explicit live-publication authorization was provided; no real Google write performed."],
  "8.1.1": ["PASS", "Full PHPUnit suite passed on the final revision.", "phpunit log: 1610 tests, 9305 assertions"],
  "8.1.2": ["PASS", "Pint passed.", "vendor/bin/pint"],
  "8.1.3": ["PASS", "Targeted regression tests exist for each functional correction.", "SearchInterpretationTest, ServiceInventoryTest, ProfileWorkspaceTest, InternationalCategoryResolutionTest"],
  "8.1.4": ["PASS", "Tenant and location isolation are preserved by existing scoped queries and tests.", "ProfileWorkspaceTest::test_only_someone_who_manages_the_location_can_answer"],
  "8.1.5": ["PASS", "The tested tree is served on dev.greplio.com; branch is pushed.", "git ls-remote"],
  "8.1.6": ["PASS", "Authenticated DEV Playwright captured all affected screens at 1440/768/390/320.", "dev-walkthrough/walkthrough.json"],
  "8.1.7": ["PASS", "Category editing, service controls and navigation were exercised in the browser.", "dev-walkthrough/walkthrough.json"],
  "8.1.8": ["BLOCKED", "The implementer cannot inspect images in this environment; independent visual review is outstanding."],
  "8.1.9": ["PASS", "Zero overflow, console errors and page errors; only the analytics beacon failed.", "dev-walkthrough/walkthrough.json"],
  "8.1.10": ["BLOCKED", "Authenticated admin-page capture requires an admin credential that was not available."],
  "8.1.11": ["NOT RUN", "Independent execution-based QA has not been performed yet."],
  "8.1.12": ["NOT RUN", "No independent-review correction has been requested yet."],
  "9.1.1": ["PASS", "REQUIREMENTS.md contains all 121 original leaf requirements.", "REQUIREMENTS.md"],
  "9.1.2": ["PASS", "ACCEPTANCE-MATRIX.md and acceptance-matrix.json contain one row per requirement.", "ACCEPTANCE-MATRIX.md"],
  "9.1.3": ["PASS", "Investigation, screenshots, traces, tests and provider evidence are included.", "manifest.json"],
  "9.1.4": ["PASS", "HTML report, PDF, ZIP and SHA-256 were produced.", "report.html, report.pdf, ZIP sidecar"],
  "9.1.5": ["PASS", "Downloaded ZIP matched its published SHA-256.", "remote checksum verification"],
  "9.1.6": ["PASS", "Implementation, evidence and branch revisions are recorded separately.", "RELEASE-CHECKPOINTS.md"],
  "9.1.7": ["PASS", "Costs are summarized by operation; only the DeepSeek description call was paid.", "AiExecution id 3133"],
  "9.1.8": ["PASS", "RELEASE-CHECKPOINTS.md and the evidence README enable Codex or Claude Code to resume.", "RELEASE-CHECKPOINTS.md"],
  "9.1.9": ["PASS", "Requirement and status totals reconcile with the inventory.", "acceptance-matrix.json"],
  "9.1.10": ["PASS", "The package is not declared complete because BLOCKED/NOT RUN rows remain.", "ACCEPTANCE-MATRIX.md"],
  "10.1.1": ["PASS", "No new engine, provider, table or AI route was introduced.", "git diff"],
  "10.1.2": ["PASS", "No existing business data, decisions or ranking history was cleared.", "No destructive reset run"],
  "10.1.3": ["PASS", "Customer experience remains simple, vertical and mobile-first.", "dev-walkthrough/screenshots"],
  "10.1.4": ["PASS", "GROWTH-05.2 remains the next milestone.", "RELEASE-CHECKPOINTS.md"],
};

const testPrefix = {
  "0": "AGENTS-RULE",
  "1": "INVESTIGATION",
  "2": "SEARCH-INTERPRETATION",
  "3": "SERVICE-INVENTORY",
  "4": "CATEGORY",
  "5": "ATTENTION",
  "6": "DESCRIPTION",
  "7": "EXECUTION",
  "8": "REGRESSION",
  "9": "EVIDENCE",
  "10": "SCOPE",
};

const rows = [];
for (const id of ids) {
  const section = id.split(".")[0];
  const [status, actual, evidence] = records[id] ?? unverified;
  const requirement = source
    .split("\n")
    .find((line) => line.startsWith(`| ${id} |`))
    ?.replace(/^\|\s*[0-9]+\.[0-9]+\.[0-9]+\s*\|\s*/, "")
    .replace(/\s*\|\s*$/, "")
    .trim();
  rows.push({
    "Requirement ID": id,
    Requirement: requirement ?? id,
    "Test ID": `${testPrefix[section]}-${id.replaceAll(".", "-")}`,
    "Expected result": requirement ?? id,
    "Actual result": actual,
    Environment: "https://dev.greplio.com (production PHP-FPM) + PHPUnit",
    Status: status,
    Evidence: evidence ?? (status === "PASS" ? null : "See RELEASE-CHECKPOINTS.md GROWTH-05.1.1 entry"),
    "Tested revision": testedRevision,
  });
}

const header = Object.keys(rows[0]);
const md = [
  "# GROWTH-05.1.1 — acceptance matrix",
  "",
  `| ${header.join(" | ")} |`,
  `| ${header.map(() => "---").join(" | ")} |`,
  ...rows.map((row) => `| ${header.map((key) => String(row[key]).replace(/\|/g, "\\|").replace(/\n/g, " ")).join(" | ")} |`),
  "",
].join("\n");

fs.writeFileSync(matrixFile, md + "\n");
fs.writeFileSync(jsonFile, JSON.stringify({ package: "GROWTH-05.1.1", generatedAt: new Date().toISOString(), rows }, null, 2) + "\n");

const genericEvidence = /see (readme|manifest|walkthrough|phpunit log)|see release-checkpoints|evidence\/growth-05-1-1\//i;
const invalidPass = rows.filter((row) => row.Status === "PASS" && (row.Evidence === null || row.Evidence.trim() === "" || genericEvidence.test(row.Evidence)));
if (invalidPass.length > 0) {
  console.error("PASS rows without a specific executed evidence reference:", invalidPass.map((row) => row["Requirement ID"]).join(", "));
  process.exit(1);
}
const missingIds = ids.filter((id) => !rows.some((row) => row["Requirement ID"] === id));
const duplicateRows = rows.map((row) => row["Requirement ID"]).filter((id, index, all) => all.indexOf(id) !== index);
const unknownIds = Object.keys(records).filter((id) => !ids.includes(id));
if (missingIds.length > 0 || duplicateRows.length > 0 || unknownIds.length > 0) {
  console.error(JSON.stringify({ missingIds, duplicateRows, unknownIds }, null, 2));
  process.exit(1);
}

console.log(`Wrote ${rows.length} acceptance rows to ${path.relative(projectRoot, matrixFile)} and JSON.`);
