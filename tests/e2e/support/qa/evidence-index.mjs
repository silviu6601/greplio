import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');
const invDir = path.join(projectRoot, 'docs/ai-gbp-manager/feature-inventory');
const registry = JSON.parse(fs.readFileSync(path.join(invDir, 'feature-registry.json'), 'utf8'));

function readJson(rel) {
  const file = path.join(invDir, rel);
  if (!fs.existsSync(file)) {
    return null;
  }
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch {
    return null;
  }
}

const dev = readJson('evidence/dev/walkthrough.json');
const local = readJson('evidence/inventory-report.json');

function link(rel) {
  const cleaned = rel.replace(/^docs\/ai-gbp-manager\//, '');
  return `[${cleaned}](../${cleaned})`;
}

// Feature evidence index
const idx = ['# Greplio feature evidence index', ''];
idx.push(`Generated ${new Date().toISOString().slice(0, 10)}. Every mandatory feature ID is listed with its UI route, implementation status and available evidence.`);
idx.push('');
idx.push('| ID | Where | Implementation | Evidence |');
idx.push('| --- | --- | --- | --- |');
for (const f of registry.features) {
  const evidence = (f.related_evidence || [])
    .map((e) => {
      const rel = e.startsWith('feature-inventory/') ? e : e;
      return link(rel.replace(/\/$/, ''));
    })
    .filter(Boolean)
    .join(', ');
  idx.push(`| ${f.id} | ${f.user_facing_route || '—'} | ${f.implementation_status} | ${evidence || 'not captured in this inventory'} |`);
}
fs.writeFileSync(path.join(invDir, 'feature-evidence-index.md'), `${idx.join('\n')}\n`);

// Control coverage matrix
const rows = [];
let identified = 0;
let exercised = 0;
let passed = 0;
let failed = 0;
let notExercised = 0;
for (const source of [dev, local]) {
  if (!source || !Array.isArray(source.controls)) {
    continue;
  }
  for (const c of source.controls) {
    identified += 1;
    if (c.status === 'PASS') {
      exercised += 1;
      passed += 1;
    } else if (c.status === 'FAIL') {
      exercised += 1;
      failed += 1;
    } else if (c.status === 'NOT EXERCISED') {
      notExercised += 1;
    }
  }
}

const ctrl = ['# Greplio control-level functional coverage matrix', ''];
ctrl.push(`Generated ${new Date().toISOString().slice(0, 10)} from the DEV and local browser walkthroughs.`);
ctrl.push('');
ctrl.push('| Count | Value |');
ctrl.push('| --- | ---: |');
ctrl.push(`| Screens inspected | ${(dev?.screens?.length || 0) + (local?.pages?.length || 0)} |`);
ctrl.push(`| Controls identified | ${identified} |`);
ctrl.push(`| Controls exercised (safe) | ${exercised} |`);
ctrl.push(`| Controls passed | ${passed} |`);
ctrl.push(`| Controls failed | ${failed} |`);
ctrl.push(`| Controls not exercised | ${notExercised} |`);
ctrl.push('');
ctrl.push('## Control inventory (sample by screen)');
ctrl.push('');
ctrl.push('| Screen | Control | Label | Status |');
ctrl.push('| --- | --- | --- | --- |');
for (const source of [dev, local]) {
  if (!source) {
    continue;
  }
  const screens = source.screens || [];
  const controls = source.controls || [];
  for (const s of screens) {
    const mine = controls.filter((c) => c.screen_id === s.id).slice(0, 40);
    for (const c of mine) {
      ctrl.push(`| ${s.id} | ${c.type} | ${(c.label || '(unlabelled)').replace(/\|/g, '/')} | ${c.status} |`);
    }
  }
}
fs.writeFileSync(path.join(invDir, 'control-coverage-matrix.md'), `${ctrl.join('\n')}\n`);

console.log('Wrote feature-evidence-index.md and control-coverage-matrix.md');
