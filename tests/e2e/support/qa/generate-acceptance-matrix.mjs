import fs from "node:fs";
import path from "node:path";
import { parseExecutionArtifact, validateRows } from "./acceptance-validator.mjs";

const projectRoot = path.resolve(import.meta.dirname, "..", "..", "..", "..");
const testedRevision = process.env.TESTED_SHA || "";
const evidenceDir = process.argv[2]
  ? path.resolve(projectRoot, process.argv[2])
  : path.join(projectRoot, "docs/ai-gbp-manager/evidence/growth-05-1-3");
const packageName = path.basename(evidenceDir).toUpperCase();
const requirementsFile = path.join(evidenceDir, "REQUIREMENTS.md");
const testMapFile = path.join(evidenceDir, "TEST-MAP.json");
const matrixFile = path.join(evidenceDir, "ACCEPTANCE-MATRIX.md");
const jsonFile = path.join(evidenceDir, "acceptance-matrix.json");

const source = fs.readFileSync(requirementsFile, "utf8");
const ids = [...source.matchAll(/^\|\s*([0-9]+\.[0-9]+\.[0-9]+)\s*\|/gm)].map((match) => match[1]);
if (new Set(ids).size !== ids.length) {
  console.error("Duplicate requirement id found.");
  process.exit(1);
}

if (testedRevision === "") {
  console.error("TESTED_SHA is required so no row can be accepted without its tested revision.");
  process.exit(1);
}

const testMap = JSON.parse(fs.readFileSync(testMapFile, "utf8"));
const mapByRequirement = new Map((testMap.rows ?? []).map((row) => [row.id, row]));

function readJson(name, fallback = {}) {
  const file = path.join(evidenceDir, name);
  if (!fs.existsSync(file)) {
    return fallback;
  }

  return JSON.parse(fs.readFileSync(file, "utf8"));
}

function artifactRevision(name) {
  const file = path.join(evidenceDir, name);
  if (!fs.existsSync(file)) {
    return null;
  }

  return parseExecutionArtifact(file).revision;
}

function assertArtifactRevisionsMatch() {
  const files = [testMap.phpunit?.file, testMap.playwright?.file, testMap.node?.file, testMap.manual?.file]
    .filter((file) => typeof file === "string" && file !== "");
  const mismatches = [];

  for (const file of files) {
    const revision = artifactRevision(file);
    if (revision !== null && revision !== testedRevision) {
      mismatches.push(`${file} records revision ${revision}, expected ${testedRevision}`);
    }
  }

  if (mismatches.length > 0) {
    console.error("Execution artifact revision mismatch:");
    console.error(mismatches.join("\n"));
    process.exit(1);
  }
}

function phpunitOutcomes(file) {
  const pathName = path.join(evidenceDir, file);
  if (!fs.existsSync(pathName)) {
    return null;
  }
  const xml = fs.readFileSync(pathName, "utf8");
  const outcomes = new Map();
  for (const match of xml.matchAll(/<testcase\b([^>]*?)(?:\/>|>(.*?)<\/testcase>)/gs)) {
    const attributes = match[1] ?? "";
    const nameMatch = attributes.match(/\bname="([^"]+)"/);
    if (nameMatch === null) {
      continue;
    }
    const body = match[2] ?? "";
    const status = /<skipped\b/i.test(body) ? "SKIPPED" : (/<failure\b|<error\b/i.test(body) ? "FAIL" : "PASS");
    outcomes.set(nameMatch[1], status);
  }

  return outcomes;
}

function lookup(record) {
  if (record.source === "phpunit") {
    const outcomes = phpunitOutcomes(testMap.phpunit?.file ?? "phpunit-junit.xml");
    if (outcomes === null) {
      return { status: "NOT RUN", actual: "PHPUnit result artifact is missing." };
    }
    const status = outcomes.get(record.testId);
    if (status === undefined) {
      return { status: "NOT RUN", actual: `PHPUnit result does not contain test ${record.testId}.` };
    }

    return status === "PASS"
      ? { status: "PASS", actual: `${record.testId} passed in the PHPUnit artifact.` }
      : { status: status === "SKIPPED" ? "NOT RUN" : "FAIL", actual: `${record.testId} ${status.toLowerCase()} in the PHPUnit artifact.` };
  }
  if (record.source === "playwright") {
    const file = testMap.playwright?.file ?? "dev-walkthrough/walkthrough.json";
    const walkthrough = readJson(file);
    const check = (walkthrough.checks ?? []).find((entry) => entry.id === record.testId
      && (record.kind === undefined || entry.kind === undefined || entry.kind === record.kind));
    if (check === undefined) {
      return { status: "NOT RUN", actual: `Playwright walkthrough does not contain ${record.testId}.` };
    }

    return { status: check.status === "pass" ? "PASS" : "FAIL", actual: `${record.testId}: ${check.observed ?? check.status}.` };
  }
  if (record.source === "node") {
    const file = testMap.node?.file ?? "node-tests.json";
    const node = readJson(file);
    const test = (node.tests ?? []).find((entry) => entry.name === record.testId);
    if (test === undefined) {
      return { status: "NOT RUN", actual: `Node test artifact does not contain ${record.testId}.` };
    }

    return { status: test.status === "pass" ? "PASS" : "FAIL", actual: `${record.testId}: ${test.status}.` };
  }
  if (record.source === "manual") {
    const manual = readJson(testMap.manual?.file ?? "manual-verification.json");
    const entry = (manual.records ?? []).find((item) => item.id === (record.id ?? record.testId)
      || item.testId === record.testId);
    if (entry === undefined) {
      return { status: "NOT RUN", actual: "No manual verification record is present." };
    }
    if (entry.testedRevision !== testedRevision) {
      return { status: "FAIL", actual: `Manual record revision ${entry.testedRevision ?? "missing"} does not match ${testedRevision}.` };
    }

    return entry.result === "pass"
      ? { status: "PASS", actual: `${entry.observed} (reviewer ${entry.reviewer ?? "unknown"}, ${entry.timestamp ?? "no timestamp"}).` }
      : { status: entry.result === "fail" ? "FAIL" : (entry.result === "blocked" ? "BLOCKED" : "NOT RUN"), actual: entry.observed ?? entry.result ?? "No observed result." };
  }

  return { status: "NOT RUN", actual: `Unknown source ${record.source}.` };
}

function lookupRecord(record) {
  const checks = Array.isArray(record.checks) && record.checks.length > 0
    ? record.checks
    : [record];
  const outcomes = checks.map((check) => lookup(check));
  const aggregate = outcomes.some((outcome) => outcome.status === "FAIL") ? "FAIL"
    : outcomes.some((outcome) => outcome.status === "NOT RUN") ? "NOT RUN"
      : outcomes.some((outcome) => outcome.status === "BLOCKED") ? "BLOCKED"
        : "PASS";
  const actual = outcomes.map((outcome) => outcome.actual).join(" ");

  return { status: aggregate, actual };
}

const testPrefix = {
  "0": "ENG",
  "1": "INV",
  "2": "CAT",
  "3": "SVC",
  "4": "MAP",
  "5": "ATT",
  "6": "EXE",
  "7": "EVID",
  "8": "QA",
  "9": "DELIVERY",
  "10": "SCOPE",
};

const rows = ids.map((id) => {
  const requirement = source
    .split("\n")
    .find((line) => line.startsWith(`| ${id} |`))
    ?.replace(/^\|\s*[0-9]+\.[0-9]+\.[0-9]+\s*\|\s*/, "")
    .replace(/\s*\|\s*$/, "")
    .trim() ?? id;
  const record = mapByRequirement.get(id);
  const section = id.split(".")[0];
  const testId = record?.checks?.map((check) => check.testId).join(", ")
    ?? record?.testId
    ?? `${testPrefix[section]}-${id.replaceAll(".", "-")}`;
  const outcome = record === undefined
    ? { status: "NOT RUN", actual: "No test mapping or execution record is recorded for this requirement." }
    : lookupRecord(record);

  return {
    "Requirement ID": id,
    Requirement: requirement,
    "Test ID": testId,
    "Expected result": requirement,
    "Actual result": outcome.actual,
    Environment: "https://dev.greplio.com (production PHP-FPM) + PHPUnit + Playwright",
    Status: outcome.status,
    Evidence: record?.evidence ?? (outcome.status === "PASS" ? "" : "See RELEASE-CHECKPOINTS.md GROWTH-05.1.3 entry"),
    "Tested revision": outcome.status === "PASS" ? testedRevision : "",
  };
});

assertArtifactRevisionsMatch();
const validationErrors = validateRows(rows, ids, ids, testedRevision, { evidenceRoot: evidenceDir });
if (validationErrors.length > 0) {
  console.error("Acceptance matrix validation failed:");
  console.error(validationErrors.join("\n"));
  process.exit(1);
}

const header = Object.keys(rows[0]);
const md = [
  `# ${packageName} — acceptance matrix`,
  "",
  `| ${header.join(" | ")} |`,
  `| ${header.map(() => "---").join(" | ")} |`,
  ...rows.map((row) => `| ${header.map((key) => String(row[key]).replace(/\|/g, "\\|").replace(/\n/g, " ")).join(" | ")} |`),
  "",
].join("\n");

fs.writeFileSync(matrixFile, md + "\n");
fs.writeFileSync(jsonFile, JSON.stringify({ package: packageName, generatedAt: new Date().toISOString(), rows }, null, 2) + "\n");

const summary = rows.reduce((counts, row) => ({ ...counts, [row.Status]: (counts[row.Status] ?? 0) + 1 }), {});
console.log(`Wrote ${rows.length} acceptance rows (${JSON.stringify(summary)}) to ${path.relative(projectRoot, matrixFile)} and JSON.`);
