import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..');
const evidenceDir = path.join(projectRoot, 'docs/ai-gbp-manager/evidence/growth-05-2-1');
const publicDir = path.join(projectRoot, 'public/growth-05-2-1-evidence');
fs.mkdirSync(publicDir, { recursive: true });

const testedRevision = process.env.TESTED_SHA || 'b8cdaede';
const read = (name) => fs.readFileSync(path.join(evidenceDir, name), 'utf8');
const walkthrough = JSON.parse(read('dev-walkthrough/walkthrough.json'));
const admin = JSON.parse(read('admin/admin-walkthrough.json'));
const nodeTests = JSON.parse(read('node-tests.json'));
const matrix = JSON.parse(read('acceptance-matrix.json'));

const phpunit = {
  tests: (read('phpunit-junit.xml').match(/<testcase\b/g) ?? []).length,
  failures: (read('phpunit-junit.xml').match(/<failure\b|<error\b/g) ?? []).length,
};
const matrixCounts = matrix.rows.reduce((counts, row) => {
  counts[row.Status] = (counts[row.Status] ?? 0) + 1;

  return counts;
}, {});

const escape = (value) => String(value ?? '')
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

const html = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>GROWTH-05.2.1 — Final Functional Closure and Independent Acceptance</title>
<style>
 body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; margin: 2rem auto; max-width: 980px; padding: 0 1rem; color: #111; line-height: 1.5; }
 h1,h2 { border-bottom: 1px solid #ddd; padding-bottom: .35rem; }
 table { border-collapse: collapse; width: 100%; margin: 1rem 0; }
 th,td { border: 1px solid #ccc; padding: .45rem; vertical-align: top; text-align: left; }
 th { background: #f5f5f5; }
 code { background: #f2f2f2; padding: .1rem .3rem; border-radius: 3px; }
 .pass { color: #166534; font-weight: 600; } .blocked { color: #92400e; font-weight: 600; } .notrun { color: #444; font-weight: 600; }
</style></head><body>
<h1>GROWTH-05.2.1 — Final Functional Closure and Independent Acceptance</h1>
<p><strong>Tested revision:</strong> <code>${escape(testedRevision)}</code></p>
<p><strong>Environment:</strong> https://dev.greplio.com (nginx + php-fpm serving the working tree), PHP 8.5.4, MySQL, authenticated DEV browser, location 106.</p>
<h2>Result summary</h2>
<ul>
<li>PHPUnit full suite: ${phpunit.tests} tests, ${phpunit.failures} failures/errors.</li>
<li>Acceptance-validator Node tests: ${nodeTests.tests.filter((t) => t.status === 'pass').length} pass, ${nodeTests.tests.filter((t) => t.status !== 'pass').length} fail.</li>
<li>Authenticated DEV Playwright: ${walkthrough.records.length} captures, ${walkthrough.summary.checksPass} pass, ${walkthrough.summary.checksFailed} fail, ${walkthrough.summary.checksBlocked} blocked; page-load ${walkthrough.summary.pageLoadChecks}, interaction ${walkthrough.summary.interactionChecks}.</li>
<li>Authenticated admin QA: ${admin.checks.filter((c) => c.status === 'pass').length} pass of ${admin.checks.length} checks.</li>
<li>Acceptance matrix: ${matrix.rows.length} rows — ${Object.entries(matrixCounts).map(([s, n]) => `${n} ${s}`).join(', ')}.</li>
</ul>
<h2>Investigation</h2>
<pre>${escape(read('INVESTIGATION.md').slice(0, 14000))}</pre>
<h2>Acceptance matrix</h2>
<table><thead><tr><th>Requirement ID</th><th>Status</th><th>Test ID</th><th>Evidence</th></tr></thead><tbody>
${matrix.rows.map((row) => `<tr><td>${escape(row['Requirement ID'])}</td><td class="${row.Status === 'PASS' ? 'pass' : row.Status === 'BLOCKED' ? 'blocked' : 'notrun'}">${escape(row.Status)}</td><td>${escape(row['Test ID'])}</td><td>${escape(row.Evidence)}</td></tr>`).join('')}
</tbody></table>
<h2>Artifacts</h2>
<ul>
<li>https://dev.greplio.com/growth-05-2-1-evidence/report.html</li>
<li>https://dev.greplio.com/growth-05-2-1-evidence/report.pdf</li>
<li>https://dev.greplio.com/growth-05-2-1-evidence/ACCEPTANCE-MATRIX.md</li>
<li>https://dev.greplio.com/growth-05-2-1-evidence/greplio-growth-05-2-1-evidence.zip</li>
<li>https://dev.greplio.com/growth-05-2-1-evidence/greplio-growth-05-2-1-evidence.zip.sha256</li>
</ul>
</body></html>`;

fs.writeFileSync(path.join(evidenceDir, 'report.html'), html + '\n');

const browser = await chromium.launch();
const page = await browser.newPage();
await page.goto('file://' + path.join(evidenceDir, 'report.html'), { waitUntil: 'load' });
await page.pdf({ path: path.join(evidenceDir, 'report.pdf'), format: 'A4', printBackground: true });
await browser.close();

for (const file of ['report.html', 'report.pdf', 'ACCEPTANCE-MATRIX.md', 'acceptance-matrix.json']) {
  fs.copyFileSync(path.join(evidenceDir, file), path.join(publicDir, file));
}

// Zip the sanitized evidence directory (excluding the zip and sha sidecars).
const zipName = 'greplio-growth-05-2-1-evidence.zip';
const zipPath = path.join(evidenceDir, zipName);
fs.rmSync(zipPath, { force: true });
execFileSync('zip', ['-qr', zipPath, '.', '-x', `${zipName}`, `${zipName}.sha256`], { cwd: evidenceDir });
const digest = crypto.createHash('sha256').update(fs.readFileSync(zipPath)).digest('hex');
fs.writeFileSync(`${zipPath}.sha256`, `${digest}  ${zipName}\n`);
fs.copyFileSync(zipPath, path.join(publicDir, zipName));
fs.copyFileSync(`${zipPath}.sha256`, path.join(publicDir, `${zipName}.sha256`));

console.log(`Evidence package written. ZIP ${digest}`);
