import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, "..");
const evidenceDir = path.join(projectRoot, "docs/ai-gbp-manager/evidence/growth-05-2");
const publicDir = path.join(projectRoot, "public/growth-05-2-evidence");
fs.mkdirSync(publicDir, { recursive: true });

const testedRevision = process.env.TESTED_SHA || "bfc91a0e";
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
  <title>GROWTH-05.2 — Google Profile Optimization Execution and Verification</title>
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
  <h1>GROWTH-05.2 — Google Profile Optimization Execution and Verification</h1>
  <p><strong>Tested revision:</strong> <code>${escape(testedRevision)}</code></p>
  <p><strong>Environment:</strong> Laravel, PHP 8.5.4, MySQL, authenticated DEV browser (<code>https://dev.greplio.com</code>), location 106.</p>

  <h2>Result summary</h2>
  <ul>
    <li>PHPUnit full suite: ${phpunit.tests} tests, ${phpunit.failures + phpunit.errors} failures/errors, ${phpunit.skipped} skipped.</li>
    <li>Acceptance-validator Node tests: ${nodeTests.tests.filter((t) => t.status === "pass").length} pass, ${nodeTests.tests.filter((t) => t.status !== "pass").length} fail.</li>
    <li>Authenticated DEV Playwright: ${walkthrough.records.length} captures, ${walkthrough.consoleErrors.length} console errors, ${walkthrough.pageErrors.length} page errors, ${walkthrough.failedRequests.length} failed requests.</li>
    <li>Page-load checks: ${walkthrough.summary.pageLoadChecks}; interaction checks: ${walkthrough.summary.interactionChecks}; ${walkthrough.summary.checksPass} pass, ${walkthrough.summary.checksFailed} fail, ${walkthrough.summary.checksBlocked} blocked.</li>
    <li>Acceptance matrix: ${matrix.rows.length} rows — ${Object.entries(matrixCounts).map(([status, count]) => `${count} ${status}`).join(", ")}.</li>
  </ul>

  <h2>What was delivered</h2>
  <ul>
    <li>A reconciliation command reprocesses retained intelligence under current rules, resolves the duplicated service questions and stale ranking freshness, and is idempotent.</li>
    <li>Home and Services now share one deterministic service-decision count.</li>
    <li>Verified predefined services are written as structured service identities while the complete existing provider list is preserved.</li>
    <li>Provider execution is verified only after an authorized read-back, refreshes the Business Twin fact and completes the opportunity only on matching evidence.</li>
    <li>The acceptance validator now parses real execution metadata, revisions and outcomes, and rejects requirement-ID-only or older-revision failed evidence.</li>
  </ul>

  <h2>Investigation</h2>
  <pre>${escape(fs.readFileSync(path.join(evidenceDir, "INVESTIGATION.md"), "utf8").slice(0, 12000))}</pre>

  <h2>Acceptance matrix</h2>
  <table>
    <thead><tr><th>Requirement ID</th><th>Status</th><th>Test ID</th><th>Evidence</th></tr></thead>
    <tbody>
      ${matrix.rows.map((row) => `<tr><td>${escape(row["Requirement ID"])}</td><td class="${row.Status === "PASS" ? "pass" : row.Status === "BLOCKED" ? "blocked" : "notrun"}">${escape(row.Status)}</td><td>${escape(row["Test ID"])}</td><td>${escape(row.Evidence)}</td></tr>`).join("")}
    </tbody>
  </table>

  <h2>Artifacts</h2>
  <ul>
    <li><a href="https://dev.greplio.com/growth-05-2-evidence/report.html">Standalone HTML report</a></li>
    <li><a href="https://dev.greplio.com/growth-05-2-evidence/report.pdf">PDF report</a></li>
    <li><a href="https://dev.greplio.com/growth-05-2-evidence/ACCEPTANCE-MATRIX.md">Acceptance matrix</a></li>
    <li><a href="https://dev.greplio.com/growth-05-2-evidence/greplio-growth-05-2-evidence.zip">Evidence ZIP</a></li>
    <li><a href="https://dev.greplio.com/growth-05-2-evidence/greplio-growth-05-2-evidence.zip.sha256">SHA-256 checksum</a></li>
  </ul>
</body>
</html>`;

fs.writeFileSync(path.join(evidenceDir, "report.html"), html + "\n");
fs.copyFileSync(path.join(evidenceDir, "report.html"), path.join(publicDir, "report.html"));
fs.copyFileSync(path.join(evidenceDir, "ACCEPTANCE-MATRIX.md"), path.join(publicDir, "ACCEPTANCE-MATRIX.md"));
fs.copyFileSync(path.join(evidenceDir, "acceptance-matrix.json"), path.join(publicDir, "acceptance-matrix.json"));
console.log(`Wrote ${path.relative(projectRoot, path.join(evidenceDir, "report.html"))} and public copy.`);
