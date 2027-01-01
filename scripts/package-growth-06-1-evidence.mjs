import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const evidence = path.join(root, 'docs/ai-gbp-manager/evidence/growth-06-1');
const matrix = JSON.parse(fs.readFileSync(path.join(evidence, 'acceptance-matrix.json'), 'utf8'));
const gallery = JSON.parse(fs.readFileSync(path.join(evidence, 'gallery.json'), 'utf8'));
const totals = matrix.rows.reduce((all, row) => ({ ...all, [row.Status]: (all[row.Status] ?? 0) + 1 }), {});
const sha256 = (file) => createHash('sha256').update(fs.readFileSync(file)).digest('hex');
const walk = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
  const full = path.join(dir, entry.name);
  return entry.isDirectory() ? walk(full) : [full];
});

const temporaryEvents = path.join(evidence, 'node-events.ndjson');
if (fs.existsSync(temporaryEvents)) fs.unlinkSync(temporaryEvents);

const manifest = {
  package: 'GROWTH-06.1',
  title: 'Automatic Google Business Profile content generation and verification',
  tested_revision: 'ae540476',
  evidence_revision: null,
  environment: 'https://dev.greplio.com',
  generated_at: new Date().toISOString(),
  decision: 'NOT COMPLETE — mandatory NOT RUN and BLOCKED rows remain; independent acceptance not granted',
  acceptance_totals: totals,
  real_execution: {
    final_private_drafts: gallery.final_drafts.length,
    provider_requests: gallery.ai_executions.length,
    final_gallery_cost_usd: gallery.cost_summary.final_gallery_cost_usd,
    correction_inclusive_cost_usd: gallery.cost_summary.recorded_estimated_cost_usd,
    external_google_publications: 0,
  },
  evidence: [
    'README.md',
    'INVESTIGATION.md',
    'PLAN.md',
    'REUSE-MATRIX.md',
    'WORKFLOW.md',
    'REQUIREMENTS.md',
    'ACCEPTANCE-MATRIX.md',
    'acceptance-matrix.json',
    'manual-verification.json',
    'TEST-MAP.json',
    'gallery.json',
    'AI-EXECUTION-AND-COST.md',
    'BROWSER-INTERACTION-RESULTS.md',
    'SCHEDULER-QUEUE-EVIDENCE.md',
    'QUALITY-EVALUATION-F2619477.json',
    'QUALITY-EVALUATION-F2619477.md',
    'INDEPENDENT-EXECUTION-QA.json',
    'INDEPENDENT-EXECUTION-QA.md',
    'visual-review.json',
    'phpunit-junit.xml',
    'node-tests.json',
    'pint.txt',
    'dev-walkthrough/walkthrough.json',
    'report.html',
    'report.pdf',
  ],
  unresolved: [
    'Independent image-capable visual inspection is NOT RUN.',
    'Several named mandatory regression branches are NOT RUN and listed in ACCEPTANCE-MATRIX.md.',
    'Real Google publication/read-back is BLOCKED by package scope.',
  ],
};
fs.writeFileSync(path.join(evidence, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n');

const checksumFiles = walk(evidence)
  .filter((file) => !/\.zip$|checksums\.sha256$|\.zip\.sha256$/.test(file))
  .sort();
const checksums = checksumFiles.map((file) => `${sha256(file)}  ${path.relative(evidence, file).replaceAll(path.sep, '/')}`).join('\n') + '\n';
fs.writeFileSync(path.join(evidence, 'checksums.sha256'), checksums);

const temporaryZip = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'greplio-growth-06-1-')), 'greplio-growth-06-1-evidence.zip');
execFileSync('zip', ['-q', '-r', temporaryZip, '.'], { cwd: evidence });
const zipName = 'greplio-growth-06-1-evidence.zip';
const zipFile = path.join(evidence, zipName);
fs.copyFileSync(temporaryZip, zipFile);
fs.writeFileSync(`${zipFile}.sha256`, `${sha256(zipFile)}  ${zipName}\n`);

const publicDir = path.join(root, 'public/growth-06-1-evidence');
fs.rmSync(publicDir, { recursive: true, force: true });
fs.cpSync(evidence, publicDir, { recursive: true });

console.log(`Packaged ${checksumFiles.length} checksummed files; SHA-256 ${sha256(zipFile)}.`);
