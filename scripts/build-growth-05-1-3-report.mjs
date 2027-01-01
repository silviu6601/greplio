import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, "..");
const evidenceDir = path.join(projectRoot, "docs/ai-gbp-manager/evidence/growth-05-1-3");
const publicDir = path.join(projectRoot, "public/growth-05-1-3-evidence");
fs.mkdirSync(publicDir, { recursive: true });

const testedRevision = process.env.TESTED_SHA || "f41c6b2c";
const read = (name) => fs.readFileSync(path.join(evidenceDir, name), "utf8");
const walkthrough = JSON.parse(read("dev-walkthrough/walkthrough.json"));
const nodeTests = JSON.parse(read("node-tests.json"));
const phpunitXml = read("phpunit-junit.xml");
const matrix = JSON.parse(read("acceptance-matrix.json"));

const phpunitCount = (pattern) => {
  const matches = phpunitXml.match(pattern) ?? [];
  return matches.length;
};
const phpunit = {
  tests: phpunitCount(/<testcase\b/g),
  failures: phpunitCount(/<failure\b/g),
  errors: phpunitCount(/<error\b/g),
  skipped: phpunitCount(/<skipped\b/g),
};
const matrixCounts = matrix.rows.reduce((counts, row) => {
  counts[row.Status] = (counts[row.Status] ?? 0) + 1;

  return counts;
}, {});

const escape = (value) => String(value ?? "")
  .replace(/&/g, "&amp;")
  .replace(/</g, "&lt;")
  .replace(/>/g, "&gt;")
  .replace(/"/g, "&quot;");

const html = `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>GROWTH-05.1.3 — Focused Profile Optimization and Acceptance Closure</title>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; margin: 2rem auto; max-width: 980px; padding: 0 1rem; color: #111; line-height: 1.5; }
    h1, h2 { border-bottom: 1px solid #ddd; padding-bottom: .35rem; }
    table { border-collapse: collapse; width: 100%; margin: 1rem 0; }
    th, td { border: 1px solid #ccc; padding: .45rem; vertical-align: top; text-align: left; }
    th { background: #f5f5f5; }
    code { background: #f2f2f2; padding: .1rem .3rem; border-radius: 3px; }
    .pass { color: #166534; font-weight: 600; }
    .blocked { color: #92400e; font-weight: 600; }
    .notrun { color: #444; font-weight: 600; }
  </style>
</head>
<body>
  <h1>GROWTH-05.1.3 — Focused Profile Optimization and Acceptance Closure</h1>
  <p><strong>Tested revision:</strong> <code>${escape(testedRevision)}</code></p>
  <p><strong>Environment:</strong> Laravel 13.44.1, PHP 8.5.4, MySQL, authenticated DEV browser (<code>https://dev.greplio.com</code>), location 106.</p>

  <h2>Result summary</h2>
  <ul>
    <li>PHPUnit full suite: ${phpunit.tests} tests, ${phpunit.failures + phpunit.errors} failures/errors, ${phpunit.skipped} skipped.</li>
    <li>Acceptance-validator Node tests: ${nodeTests.tests.filter((t) => t.status === "pass").length} pass, ${nodeTests.tests.filter((t) => t.status !== "pass").length} fail.</li>
    <li>Authenticated DEV Playwright: ${walkthrough.records.length} captures, ${walkthrough.consoleErrors.length} console errors, ${walkthrough.pageErrors.length} page errors, ${walkthrough.failedRequests.length} failed requests.</li>
    <li>Real interaction checks: ${walkthrough.summary.checksPass} pass, ${walkthrough.summary.checksFailed} fail, ${walkthrough.summary.checksBlocked} blocked.</li>
    <li>Acceptance matrix: ${matrix.rows.length} rows — ${Object.entries(matrixCounts).map(([status, count]) => `${count} ${status}`).join(", ")}.</li>
  </ul>

  <h2>What was corrected</h2>
  <ul>
    <li>Category editor now uses the canonical resolver's localized label instead of the raw provider label, while keeping the canonical Google category id unchanged.</li>
    <li>Equivalent service wordings such as Endodontic Treatment and Tratamentul Endodontic now share one deterministic owner decision; original phrases are preserved as alternate evidence.</li>
    <li>Root Canal Specialist is recognized as a practitioner title and is no longer offered as a service to confirm.</li>
    <li>Declined services no longer reappear through equivalent wordings or catalogue suggestions.</li>
    <li>Maps freshness distinguishes the latest successful measurement from the oldest active measurement; failed or pending scans never advance freshness.</li>
    <li>Owner attention no longer double-counts a recommendation that already has a corresponding short question.</li>
    <li>The acceptance generator no longer contains hardcoded PASS outcomes, and the validator now rejects fabricated, empty or unrelated evidence artifacts.</li>
  </ul>

  <h2>Investigation</h2>
  <pre>${escape(fs.readFileSync(path.join(evidenceDir, "INVESTIGATION.md"), "utf8").slice(0, 12000))}</pre>

  <h2>Artifacts</h2>
  <ul>
    <li><a href="https://dev.greplio.com/growth-05-1-3-evidence/report.html">Standalone HTML report</a></li>
    <li><a href="https://dev.greplio.com/growth-05-1-3-evidence/report.pdf">PDF report</a></li>
    <li><a href="https://dev.greplio.com/growth-05-1-3-evidence/ACCEPTANCE-MATRIX.md">Acceptance matrix</a></li>
    <li><a href="https://dev.greplio.com/growth-05-1-3-evidence/greplio-growth-05-1-3-evidence.zip">Evidence ZIP</a></li>
    <li><a href="https://dev.greplio.com/growth-05-1-3-evidence/greplio-growth-05-1-3-evidence.zip.sha256">SHA-256 checksum</a></li>
  </ul>
</body>
</html>`;

fs.writeFileSync(path.join(evidenceDir, "report.html"), html + "\n");
fs.copyFileSync(path.join(evidenceDir, "report.html"), path.join(publicDir, "report.html"));
fs.copyFileSync(path.join(evidenceDir, "ACCEPTANCE-MATRIX.md"), path.join(publicDir, "ACCEPTANCE-MATRIX.md"));
fs.copyFileSync(path.join(evidenceDir, "acceptance-matrix.json"), path.join(publicDir, "acceptance-matrix.json"));
console.log(`Wrote ${path.relative(projectRoot, path.join(evidenceDir, "report.html"))} and public copy.`);
