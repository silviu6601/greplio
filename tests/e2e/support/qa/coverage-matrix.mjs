import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');
const registryPath = path.join(projectRoot, 'docs/ai-gbp-manager/feature-inventory/feature-registry.json');
const outPath = path.join(projectRoot, 'docs/ai-gbp-manager/feature-inventory/feature-coverage-matrix.md');

const registry = JSON.parse(fs.readFileSync(registryPath, 'utf8'));
const features = registry.features;
const mandatory = new Set(registry.frozen_denominator.mandatory_feature_ids);

function mandatoryFeatures() {
  return features.filter((f) => mandatory.has(f.id));
}

function count(fn) {
  return mandatoryFeatures().filter(fn).length;
}

const total = mandatory.size;
const fullyImplemented = count((f) => f.implementation_status === 'implemented');
const implementedUnverified = count((f) => f.implementation_status === 'implemented_unverified');
const partial = count((f) => f.implementation_status === 'partial');
const missing = count((f) => f.implementation_status === 'missing');
const browserVerified = count((f) => f.browser_verification_status === 'verified_local');
const browserPartial = count((f) => f.browser_verification_status === 'partial');
const realDataVerified = count((f) => f.real_data_verification_status === 'verified');
const fixtureOnly = count((f) => f.real_data_verification_status === 'fixture_only');
const externallyBlocked = count((f) => f.real_data_verification_status === 'externally_blocked' || f.implementation_status === 'implemented_unverified');
const accepted = count((f) => f.independent_acceptance_status === 'accepted');
const pending = count((f) => f.independent_acceptance_status === 'pending');

function pct(n) {
  return total === 0 ? '0.0%' : `${((n / total) * 100).toFixed(1)}%`;
}

const lines = [];
lines.push('# Greplio feature coverage matrix');
lines.push('');
lines.push(`Generated ${new Date().toISOString().slice(0, 10)} from \`feature-registry.json\` (tested revision \`${registry.tested_revision.slice(0, 7)}\`).`);
lines.push('The denominator is frozen: owner-approved mandatory customer-value and operational features. Billing (GB-01) is excluded as explicitly deferred by owner decision.');
lines.push('');
lines.push('## Coverage summary');
lines.push('');
lines.push('| Axis | Count | Percent of frozen denominator |');
lines.push('| --- | ---: | ---: |');
lines.push(`| Total approved mandatory requirements | ${total} | — |`);
lines.push(`| Fully implemented | ${fullyImplemented} | ${pct(fullyImplemented)} |`);
lines.push(`| Implemented but unverified (live/external) | ${implementedUnverified} | ${pct(implementedUnverified)} |`);
lines.push(`| Partially implemented | ${partial} | ${pct(partial)} |`);
lines.push(`| Missing | ${missing} | ${pct(missing)} |`);
lines.push(`| Browser-verified (local, full) | ${browserVerified} | ${pct(browserVerified)} |`);
lines.push(`| Browser-verified (partial) | ${browserPartial} | ${pct(browserPartial)} |`);
lines.push(`| Real-data-verified | ${realDataVerified} | ${pct(realDataVerified)} |`);
lines.push(`| Fixture-only data verification | ${fixtureOnly} | ${pct(fixtureOnly)} |`);
lines.push(`| Externally blocked / unverified live | ${externallyBlocked} | ${pct(externallyBlocked)} |`);
lines.push(`| Independently accepted | ${accepted} | ${pct(accepted)} |`);
lines.push(`| Independent acceptance pending | ${pending} | ${pct(pending)} |`);
lines.push('');
lines.push('These percentages are deliberately separate. There is no combined score; a feature can be implemented locally while still being browser-unverified, real-data-unverified or externally blocked.');
lines.push('');
lines.push('## Feature status table');
lines.push('');
lines.push('| ID | Feature | Scope | Implementation | Browser | Real data | Independent | Blockers |');
lines.push('| --- | --- | --- | --- | --- | --- | --- | --- |');
for (const f of features) {
  const scope = f.scope === 'customer' ? 'customer' : f.scope === 'admin' ? 'admin' : 'billing-deferred';
  lines.push(`| ${f.id} | ${f.product_requirement} | ${scope} | ${f.implementation_status} | ${f.browser_verification_status} | ${f.real_data_verification_status} | ${f.independent_acceptance_status} | ${(f.known_blockers || '').replace(/\|/g, '/')} |`);
}
lines.push('');
lines.push('## Non-passing mandatory IDs');
lines.push('');
const nonPassing = mandatoryFeatures().filter((f) => f.implementation_status !== 'implemented' || f.browser_verification_status === 'none' || f.independent_acceptance_status !== 'accepted');
if (nonPassing.length === 0) {
  lines.push('None.');
} else {
  lines.push('| ID | Reason not fully passing |');
  lines.push('| --- | --- |');
  for (const f of nonPassing) {
    const reasons = [];
    if (f.implementation_status === 'partial') reasons.push('partial implementation');
    if (f.implementation_status === 'missing') reasons.push('missing');
    if (f.implementation_status === 'implemented_unverified') reasons.push('implemented but live-unverified');
    if (f.browser_verification_status === 'none') reasons.push('no browser verification');
    if (f.browser_verification_status === 'partial') reasons.push('partial browser verification');
    if (f.real_data_verification_status === 'externally_blocked') reasons.push('externally blocked');
    if (f.real_data_verification_status === 'fixture_only') reasons.push('fixture-only data');
    if (f.independent_acceptance_status === 'pending') reasons.push('independent acceptance pending');
    lines.push(`| ${f.id} | ${reasons.join(', ') || 'open'} |`);
  }
}
lines.push('');

fs.writeFileSync(outPath, `${lines.join('\n')}\n`);
console.log(`Wrote ${path.relative(projectRoot, outPath)} with ${total} mandatory features.`);
