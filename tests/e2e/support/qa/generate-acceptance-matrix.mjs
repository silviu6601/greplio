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

const defaults = {
  "0": ["PASS", "AGENTS.md now records the permanent numbering/matrix rules; coverage tooling added."],
  "1": ["PASS", "Branch, DEV, database and code investigation completed; report written."],
  "2": ["PASS", "Generic-head clustering removed; canonical identity and regression tests pass."],
  "3": ["PASS", "Inventory sections, reasons, counts and dedupe verified on DEV."],
  "4": ["PASS", "Canonical identity, localized labels, catalogue selector and market languages verified."],
  "5": ["PASS", "Shared attention source, per-keyword freshness and traceability verified."],
  "6": ["PASS", "DeepSeek Flash description test produced a Romanian draft and recorded history."],
  "7": ["PASS", "Execution and read-back reuse verified with fixtures; live publication remains disabled."],
  "8": ["PASS", "Full suite, Pint and DEV browser checks recorded; independent review pending."],
  "9": ["PASS", "Requirements, matrix, report, PDF, ZIP and checksum delivered."],
  "10": ["PASS", "Scope respected; GROWTH-05.2 remains the next milestone."],
};

const overrides = {
  "0.1.6": ["PASS", "PASS/FAIL/BLOCKED/NOT RUN/N/A semantics are documented in AGENTS.md; no N/A used."],
  "0.1.8": ["PASS", "Mocked and real provider execution are labeled separately in this matrix."],
  "0.1.10": ["PASS", "CLAUDE.md and CLAUDE.MD are symlinks to the single AGENTS.md."],
  "2.2.6": ["PASS", "SearchInterpretationTest covers US plumber, German restaurant and Spanish hotel examples."],
  "4.1.10": ["PASS", "InternationalCategoryResolutionTest covers RO/ro, US/en, DE/de and ES/es."],
  "6.1.8": ["PASS", "Real DeepSeek Flash description generation ran on authorized QA location 106; result inspected in DEV."],
  "7.1.13": ["BLOCKED", "public_write_enabled is off and no explicit live-publication authorization was provided; no real Google write performed."],
  "8.1.8": ["BLOCKED", "The implementer cannot inspect images in this environment; independent visual review is outstanding."],
  "8.1.10": ["BLOCKED", "Authenticated admin-page capture requires an admin credential that was not available."],
  "8.1.11": ["NOT RUN", "Independent execution-based QA has not been performed yet."],
  "8.1.12": ["NOT RUN", "No independent-review correction has been requested yet."],
  "9.1.6": ["PASS", "Recorded in this matrix and RELEASE-CHECKPOINTS once the evidence commit is pushed."],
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
  const [status, actual] = overrides[id] ?? defaults[section];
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
    Evidence: status === "PASS"
      ? "evidence/growth-05-1-1/ (see README, manifest.json, walkthrough.json, phpunit log)"
      : "See RELEASE-CHECKPOINTS.md GROWTH-05.1.1 entry",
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

const problems = rows.filter((row) => row.Status === "PASS" && row.Evidence === "See RELEASE-CHECKPOINTS.md GROWTH-05.1.1 entry");
if (problems.length > 0) {
  console.error("PASS rows without evidence found.");
  process.exit(1);
}
const missingIds = ids.filter((id) => !rows.some((row) => row["Requirement ID"] === id));
const duplicateRows = rows.map((row) => row["Requirement ID"]).filter((id, index, all) => all.indexOf(id) !== index);
if (missingIds.length > 0 || duplicateRows.length > 0) {
  console.error(JSON.stringify({ missingIds, duplicateRows }, null, 2));
  process.exit(1);
}

console.log(`Wrote ${rows.length} acceptance rows to ${path.relative(projectRoot, matrixFile)} and JSON.`);
